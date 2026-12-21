package Cpanel::SSL::Auto::Provider::AutoInstallSsl;

# AutoSSL provider "AutoInstall SSL (ACME)", installed by the AutoInstall SSL plugin.
#
# The host's own ACME subscription (an ACME server address + EAB key ID + EAB HMAC key, entered in
# WHM > Plugins > AutoInstall SSL > Settings) takes the place of Let's Encrypt for the whole server.
# Everything else - the orders, the HTTP and DNS proof, installing the certificates and renewing them -
# is cPanel's own Let's Encrypt provider: this module subclasses it and changes only
#   - which ACME server is used and how the account is registered (EAB),
#   - names the subscription does not cover: the ACME server refuses a whole order for one such name
#     ("identifier has not been delegated"), so those names are found, left out and reported per name,
#   - which certificates count as AutoSSL's own: only the ones this provider issued (by serial number),
#     never other certificates from the same authority (a bought certificate is never replaced).
#
# Files, all root:root 0600 in /var/cpanel/autoinstallssl/:
#   acme.json          the ACME server + EAB keys (written by the WHM page only)
#   acme-account.json  the ACME account this server registered with them (key + account URL)
#   acme-issued.json   serial numbers of the certificates this provider issued
#   acme-refused.json  names the ACME server refused, left out for REFUSED_TTL seconds (shorter than AutoSSL's
#                      3-hour cycle, so a name just added to the subscription is asked again on the next run)
# No key is ever logged.

use strict;
use warnings;

use feature qw(signatures);
no warnings 'experimental::signatures';    ## no critic qw(Warn)

use parent qw( Cpanel::SSL::Auto::Provider::LetsEncrypt );

use Cpanel::Exception ();
use JSON              ();

use constant {
    DISPLAY_NAME     => 'AutoInstall SSL (ACME)',
    CHECK_FREQUENCY  => '3hours',
    REFUSED_TTL      => 3600,
    FINALIZE_WAIT    => 300,
    MAX_PROBE_ORDERS => 120,
};

our $DIR = '/var/cpanel/autoinstallssl';

sub _file ($name) { return "$DIR/$name" }

#----------------------------------------------------------------------
# settings and state files

sub _read_json ($path) {
    open( my $fh, '<', $path ) or return undef;
    local $/;
    my $text = <$fh>;
    close $fh;
    my $data = eval { JSON::decode_json($text) };
    return ref $data eq 'HASH' ? $data : undef;
}

sub _write_json ( $path, $data ) {
    my $temp = "$path.tmp.$$";
    my $old  = umask 077;
    my $ok   = open( my $fh, '>', $temp );
    umask $old;
    die "AutoInstall SSL: cannot write $path" if !$ok;
    print {$fh} JSON->new->canonical->encode($data);
    close $fh or die "AutoInstall SSL: cannot write $path";
    chmod 0600, $temp;
    rename $temp, $path or die "AutoInstall SSL: cannot write $path";
    return;
}

# the ACME server + EAB keys the host entered, or an exception that says where to enter them
sub _settings {
    my $s = _read_json( _file('acme.json') );
    if ( !$s || !$s->{'directory'} || !$s->{'kid'} || !$s->{'hmac'} ) {
        die Cpanel::Exception->create_raw('AutoInstall SSL (ACME) has no ACME subscription yet. Enter its ACME server and EAB keys in WHM > Plugins > AutoInstall SSL > Settings.');
    }
    return $s;
}

sub _host_and_path ($url) {
    my ( $host, $path ) = $url =~ m{\Ahttps://([A-Za-z0-9.-]+(?::[0-9]+)?)(/[^\s?#]*)?\z} or die Cpanel::Exception->create_raw('AutoInstall SSL (ACME): the ACME server address is not an https address.');
    return ( $host, ( defined $path && length $path ) ? $path : '/' );
}

#----------------------------------------------------------------------
# the ACME client: cPanel's bundled Net::ACME2, pointed at the subscription's server

{

    package Cpanel::SSL::Auto::Provider::AutoInstallSsl::ACME;

    use parent qw( Net::ACME2 );

    sub HOST ( $class, %opts ) { return $opts{'sa_host'} }

    sub DIRECTORY_PATH ($self) { return ref $self ? $self->{'sa_path'} : '/' }

    sub new ( $class, %opts ) {
        my $self = $class->SUPER::new(%opts);
        $self->{'sa_path'} = $opts{'sa_path'};
        return $self;
    }

    # RFC 8555 7.5.1: the client answers a challenge with an empty JSON object. Net::ACME2 still sends the
    # draft-era {"keyAuthorization": ...}; some servers accept it, DigiCert refuses it ("Non empty payload").
    sub accept_challenge ( $self, $challenge_obj ) {
        return Net::ACME2::PromiseUtil::then( $self->_post_url( $challenge_obj->url(), {} ), sub { undef } );
    }
}

# A new account key is made whenever the server or the EAB key ID changes: an account belongs to one subscription.
sub _account ($s) {
    my $acc = _read_json( _file('acme-account.json') );
    if ( !$acc || ( $acc->{'directory'} // '' ) ne $s->{'directory'} || ( $acc->{'kid'} // '' ) ne $s->{'kid'} || !$acc->{'key_pem'} ) {
        $acc = { directory => $s->{'directory'}, kid => $s->{'kid'}, key_pem => _create_account_key() };
        _write_json( _file('acme-account.json'), $acc );
    }
    return $acc;
}

sub _create_account_key {
    local ( $!, $@ );
    require Net::SSLeay;
    my $pk  = Net::SSLeay::EVP_PKEY_new();
    my $gen = Net::SSLeay::EC_KEY_generate_key('secp384r1') or Net::SSLeay::die_now('failed to generate secp384r1 key!');
    Net::SSLeay::EVP_PKEY_assign_EC_KEY( $pk, $gen );
    return Net::SSLeay::PEM_get_string_PrivateKey($pk);
}

sub _get_acme ($self) {    ## no critic qw(Proto)
    $self = {} if !ref $self;
    return $self->{'_acme'} ||= do {
        my $s   = _settings();
        my $acc = _account($s);
        my ( $host, $path ) = _host_and_path( $s->{'directory'} );
        Cpanel::SSL::Auto::Provider::AutoInstallSsl::ACME->new(
            key     => $acc->{'key_pem'},
            key_id  => $acc->{'key_id'},
            sa_host => $host,
            sa_path => $path,
        );
    };
}

#----------------------------------------------------------------------
# provider interface

# CAA: the domain of the authority that really issues. Set in WHM ("CAA domain"), known from the ACME server's host,
# or else the host's last two labels (acme.example-ca.com -> example-ca.com)
my @KNOWN_CAA = (
    [ 'sectigo.com'     => 'sectigo.com' ],
    [ 'zerossl.com'     => 'sectigo.com' ],
    [ 'digicert.com'    => 'digicert.com' ],
    [ 'letsencrypt.org' => 'letsencrypt.org' ],
    [ 'buypass.com'     => 'buypass.com' ],
    [ 'globalsign.com'  => 'globalsign.com' ],
    [ 'ssl.com'         => 'ssl.com' ],
    [ 'pki.goog'        => 'pki.goog' ],
);

sub CAA_STRING ($self) {    ## no critic qw(Proto)
    my $s   = eval { _settings() } or return 'invalid.invalid';
    my $caa = lc( $s->{'caa'} // '' );
    return $caa if length $caa <= 253 && $caa =~ m{\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+\z};
    my ($host) = _host_and_path( $s->{'directory'} );
    $host = lc $host;
    $host =~ s/:[0-9]+\z//;
    for my $known (@KNOWN_CAA) {
        my ( $suffix, $issuer ) = @{$known};
        return $issuer if $host eq $suffix || $host =~ m{\.\Q$suffix\E\z};
    }
    my @labels = split /\./, $host;
    return @labels > 2 ? join( '.', @labels[ -2, -1 ] ) : $host;
}

sub SPECS {
    return {
        'DELIVERY_METHOD'       => 'api',
        'AVERAGE_DELIVERY_TIME' => 60,
        'VALIDITY_PERIOD'       => 90 * 86400,
    };
}

sub PROPERTIES ($self) {    ## no critic qw(Proto)
    my $acme  = eval { $self->_get_acme() } or return ( account_id => undef, terms_of_service => undef, terms_of_service_accepted => 0 );
    my $terms = eval { $acme->get_terms_of_service() };
    return (
        account_id                => $acme->key_id(),
        terms_of_service          => $terms,
        terms_of_service_accepted => $acme->key_id() ? 1 : 0,
    );
}

# Choosing the provider in WHM registers the account with the EAB keys (once per subscription).
sub EXPORT_PROPERTIES ( $self, %props ) {    ## no critic qw(Proto)
    delete $props{'terms_of_service_accepted'} or die "Must submit “terms_of_service_accepted”!";
    if ( my @keys = sort keys %props ) {
        die "Unrecognized properties: @keys";
    }
    my $acme = $self->_get_acme();
    if ( !$acme->key_id() ) {
        my $s = _settings();
        $acme->create_account(
            termsOfServiceAgreed   => 1,
            externalAccountBinding => { kid => $s->{'kid'}, mac_key => $s->{'hmac'} },
        );
        my $acc = _account($s);
        $acc->{'key_id'} = $acme->key_id() or die 'AutoInstall SSL (ACME): the ACME server gave no account.';
        _write_json( _file('acme-account.json'), $acc );
    }
    return;
}

sub RESET {
    unlink _file('acme-account.json');
    return 1;
}

#----------------------------------------------------------------------
# only certificates this provider issued are AutoSSL's own

sub _norm_serial ($serial) {
    $serial = lc( $serial // '' );
    $serial =~ s/[^0-9a-f]//g;
    $serial =~ s/\A0+//;
    return $serial;
}

sub _issued { return _read_json( _file('acme-issued.json') ) || {} }

sub CERTIFICATE_PARSE_IS_FROM_HERE ( $self, $parse ) {    ## no critic qw(Proto)
    my $serial = _norm_serial( $parse->{'serial'} );
    return ( length $serial && _issued()->{$serial} ) ? 1 : 0;
}

sub CERTIFICATE_IS_FROM_HERE ( $self, $cert_pem ) {       ## no critic qw(Proto)
    require Crypt::OpenSSL::X509;
    my $x509   = Crypt::OpenSSL::X509->new_from_string( $cert_pem, Crypt::OpenSSL::X509::FORMAT_PEM() );
    my $serial = _norm_serial( $x509->serial() );
    return ( length $serial && _issued()->{$serial} ) ? 1 : 0;
}

sub handle_new_certificate ( $self, %opts ) {    ## no critic qw(Proto)
    if ( my $pem = $opts{'certificate_pem'} ) {
        eval {
            require Crypt::OpenSSL::X509;
            my $x509   = Crypt::OpenSSL::X509->new_from_string( $pem, Crypt::OpenSSL::X509::FORMAT_PEM() );
            my $serial = _norm_serial( $x509->serial() );
            my $issued = _issued();
            my $now    = time;
            delete @{$issued}{ grep { $now - $issued->{$_} > 400 * 86400 } keys %$issued };
            $issued->{$serial} = $now if length $serial;
            _write_json( _file('acme-issued.json'), $issued );
            1;
        } or $self->log( 'warn', 'AutoInstall SSL (ACME) could not note the new certificate as its own: it may not renew it.' );
    }
    return $self->SUPER::handle_new_certificate(%opts);
}

#----------------------------------------------------------------------
# names the subscription does not cover

sub _refused_message { return 'This name is not on the ACME subscription. Add it to the subscription to include it.' }

# names named by a "not delegated" refusal, or undef when the error is something else
sub _undelegated_names ( $err, $asked ) {
    my $acme_err = ( ref $err && eval { $err->can('get') } ) ? $err->get('acme') : undef;
    my $text     = $acme_err ? ( $acme_err->detail() // '' ) : "$err";
    return undef if $text !~ /not\s+been\s+delegated|not\s+delegated/i;
    my %asked = map { lc($_) => $_ } @$asked;
    my @named;
    while ( $text =~ /\[([^\]]+)\]/g ) {
        push @named, grep { exists $asked{ lc $_ } } map { s/\A\s+|\s+\z//gr } split /[\s,]+/, $1;
    }
    return [ map { $asked{ lc $_ } } @named ];
}

sub _try_order ( $self, @domains ) {
    my $err;
    eval { Cpanel::SSL::ACME::create_order_for_domains( $self->_get_acme(), @domains ); 1 } or $err = $@ || 'error';
    return $err;
}

# Leaves out the names the ACME server refuses: known ones from the last REFUSED_TTL seconds at once, then trial
# orders (an order is free until it is finalised) until the rest is accepted. Every left-out name gets its reason.
sub _only_delegated ( $self, $domains_ar, $autossl_dcv ) {    ## no critic qw(Proto)
    my $refused = _read_json( _file('acme-refused.json') ) || {};
    my $now     = time;
    my $changed = 0;
    delete @{$refused}{ grep { $now - $refused->{$_} > REFUSED_TTL } keys %$refused } and $changed = 1;

    my $drop = sub ($name) {
        $refused->{ lc $name } = $now;
        $changed = 1;
        $autossl_dcv->add_general_failure( $name, _refused_message() );
    };

    my @keep;
    for my $name (@$domains_ar) {
        if   ( $refused->{ lc $name } ) { $autossl_dcv->add_general_failure( $name, _refused_message() ) }
        else                            { push @keep, $name }
    }

    my @out;
    my $budget = MAX_PROBE_ORDERS;
    my $max    = $self->MAX_DOMAINS_PER_CERTIFICATE() || 100;
    while ( my @chunk = splice( @keep, 0, $max ) ) {
        while ( @chunk && $budget-- > 0 ) {
            my $err = $self->_try_order(@chunk) or last;
            my $named = _undelegated_names( $err, \@chunk );
            if ( !$named ) {
                # some other answer: leave the names to cPanel's own checks, which report it
                last;
            }
            if ( !@$named ) {
                # refused without saying which name: ask one name at a time
                my @ok;
                for my $name (@chunk) {
                    last if $budget-- <= 0;
                    my $one = $self->_try_order($name);
                    if   ( $one && _undelegated_names( $one, [$name] ) ) { $drop->($name) }
                    else                                                  { push @ok, $name }
                }
                @chunk = @ok;
                last;
            }
            my %gone = map { lc($_) => 1 } @$named;
            $drop->($_) for @$named;
            @chunk = grep { !$gone{ lc $_ } } @chunk;
        }
        push @out, @chunk;
    }
    _write_json( _file('acme-refused.json'), $refused ) if $changed;
    return \@out;
}

# The ACME standard lets a server answer "processing" while it issues (the authority used here does, for about
# a minute); the Let's Encrypt provider only waits on "pending". Wait on both, at most FINALIZE_WAIT seconds.
sub _finalize_order_and_confirm ( $self, $order, $csr_pem ) {    ## no critic qw(Prototype)
    my $acme   = $self->_get_acme();
    my $status = $acme->finalize_order( $order, $csr_pem );
    my $until  = time + FINALIZE_WAIT;
    while ( $status ne 'valid' ) {
        if ( $status ne 'pending' && $status ne 'processing' ) {
            die Cpanel::Exception->create_raw("AutoInstall SSL (ACME): the certificate order failed (status: $status).");
        }
        if ( time > $until ) {
            die Cpanel::Exception->create_raw('AutoInstall SSL (ACME): the certificate authority did not issue within ' . FINALIZE_WAIT . ' seconds. AutoSSL asks again on its next run.');
        }
        sleep 3;
        $status = $acme->poll_order($order);
    }
    return;
}

sub _filter_dcv_cached_domains ( $self, $autossl_dcv ) {    ## no critic qw(Proto)
    my $domains_ar = $self->SUPER::_filter_dcv_cached_domains($autossl_dcv);
    return $domains_ar if !@$domains_ar;
    return $self->_only_delegated( $domains_ar, $autossl_dcv );
}

# cPanel's Let's Encrypt provider may change its inner methods in an update: say so in the AutoSSL log
sub ON_START_CHECK ($self) {    ## no critic qw(Proto)
    my @missing = grep { !Cpanel::SSL::Auto::Provider::LetsEncrypt->can($_) } qw(_filter_dcv_cached_domains _finalize_order_and_confirm get_vhost_dcv_errors renew_ssl);
    $self->log( 'warn', "AutoInstall SSL (ACME): this cPanel version's Let's Encrypt provider has changed (@missing missing). Please update the AutoInstall SSL plugin." ) if @missing;
    return $self->SUPER::ON_START_CHECK();
}

1;
