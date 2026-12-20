package Cpanel::API::AutoInstallSsl;

# UAPI module of the SSL plugin (CP-40). The plugin's pages and background job run as the cPanel account; calls for
# a TSS token need the hosting provider's API credentials, which only root holds. This module only hands
# the request to the root admin binary AutoInstallSsl/Gateway; every check is made there. Only accounts whose feature
# list allows the plugin can call it.

use strict;
use warnings;

our $VERSION = '1.0';

use Cpanel::AdminBin::Call ();

our %API = (
    gateway => { needs_feature => 'autoinstallssl' },
);

sub gateway {
    my ( $args, $result ) = @_;

    my $payload = $args->get('payload');
    if ( !defined $payload || $payload eq '' || length($payload) > 2_500_000 ) {
        $result->error('The request is empty or too large.');
        return;
    }

    my $answer = eval { Cpanel::AdminBin::Call::call( 'AutoInstallSsl', 'Gateway', 'CALL', $payload ) };
    if ( !defined $answer ) {
        my $err = $@ ? "$@" : 'no answer';
        $err =~ s/\s+$//;
        $result->error( 'The certificate service relay failed: ' . substr( $err, 0, 300 ) );
        return;
    }

    $result->data($answer);
    return 1;
}

1;
