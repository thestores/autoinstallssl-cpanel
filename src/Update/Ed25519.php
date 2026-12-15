<?php

declare(strict_types=1);

namespace SslPlugin\Update;

/**
 * Ed25519 signature check in plain PHP on bcmath (CP-38), for a PHP that has neither OpenSSL Ed25519 (before 8.4)
 * nor sodium. cPanel's bundled PHP always carries bcmath.
 *
 * Verification only: it handles public data (release file, signature, public key), so the arithmetic does not
 * need to run in constant time. Follows RFC 8032 section 5.1.7: the encoded point [S]B - [k]A must equal R.
 * Slow next to OpenSSL (a fraction of a second), which is fine for one check per update.
 */
final class Ed25519
{
    private const P = '57896044618658097711785492504343953926634992332820282019728792003956564819949'; // 2^255 - 19
    private const L = '7237005577332262213973186563042994240857116359379907606001950938285454250989'; // 2^252 + 27742317777372353535851937790883648493
    private const D = '37095705934669439343138083508754565189542113879843219016388785533085940283555'; // -121665/121666 mod p
    private const SQRT_M1 = '19681161376707505956807079304988542015446066515923890162744021073123829784752'; // 2^((p-1)/4) mod p
    private const BX = '15112221349535400772501151409588531511454012693041857206046113283949847762202';
    private const BY = '46316835694926478169428394003475163141307993866256225615783033603165251855960';

    public static function available(): bool
    {
        return function_exists('bcpowmod') && function_exists('hash') && in_array('sha512', hash_algos(), true);
    }

    /** True when $signature (64 raw bytes) over $message was made with $publicKey (32 raw bytes) */
    public static function verify(string $message, string $signature, string $publicKey): bool
    {
        if (strlen($signature) !== 64 || strlen($publicKey) !== 32 || !self::available()) {
            return false;
        }
        $a = self::decode($publicKey);
        if ($a === null || self::decode(substr($signature, 0, 32)) === null) {
            return false;
        }
        $s = self::number(substr($signature, 32));
        if (bccomp($s, self::L, 0) >= 0) {
            return false;
        }
        $k = bcmod(self::number(hash('sha512', substr($signature, 0, 32) . $publicKey . $message, true)), self::L, 0);
        $b = [self::BX, self::BY, '1', self::mul(self::BX, self::BY)];
        $negA = [self::sub('0', $a[0]), $a[1], $a[2], self::sub('0', $a[3])];
        $check = self::add(self::multiply($b, $s), self::multiply($negA, $k));

        return hash_equals(substr($signature, 0, 32), self::encode($check));
    }

    /** Little-endian bytes as a decimal string */
    private static function number(string $bytes): string
    {
        $n = '0';
        for ($i = strlen($bytes) - 1; $i >= 0; $i--) {
            $n = bcadd(bcmul($n, '256', 0), (string)ord($bytes[$i]), 0);
        }

        return $n;
    }

    /** A decimal string as 32 little-endian bytes */
    private static function bytes(string $n): string
    {
        $out = '';
        for ($i = 0; $i < 32; $i++) {
            $out .= chr((int)bcmod($n, '256', 0));
            $n = bcdiv($n, '256', 0);
        }

        return $out;
    }

    private static function mod(string $n): string
    {
        $r = bcmod($n, self::P, 0);

        return $r[0] === '-' ? bcadd($r, self::P, 0) : $r;
    }

    private static function mul(string $x, string $y): string
    {
        return self::mod(bcmul($x, $y, 0));
    }

    private static function sub(string $x, string $y): string
    {
        return self::mod(bcsub($x, $y, 0));
    }

    private static function pow(string $x, string $e): string
    {
        return (string)bcpowmod($x, $e, self::P, 0);
    }

    /**
     * A point (extended coordinates X, Y, Z, T) from its 32-byte encoding, null when it is not on the curve
     *
     * @return string[]|null
     */
    private static function decode(string $enc): ?array
    {
        $sign = (ord($enc[31]) >> 7) & 1;
        $enc[31] = chr(ord($enc[31]) & 0x7f);
        $y = self::number($enc);
        if (bccomp($y, self::P, 0) >= 0) {
            return null;
        }
        $yy = self::mul($y, $y);
        $u = self::sub($yy, '1');
        $v = self::mod(bcadd(self::mul(self::D, $yy), '1', 0));
        $v3 = self::mul(self::mul($v, $v), $v);
        $x = self::mul(self::mul($u, $v3), self::pow(self::mul($u, self::mul($v3, self::mul($v3, $v))), bcdiv(bcsub(self::P, '5', 0), '8', 0)));
        $vxx = self::mul($v, self::mul($x, $x));
        if ($vxx !== $u) {
            if ($vxx !== self::sub('0', $u)) {
                return null;
            }
            $x = self::mul($x, self::SQRT_M1);
        }
        if ($x === '0' && $sign === 1) {
            return null;
        }
        if ((int)bcmod($x, '2', 0) !== $sign) {
            $x = self::sub('0', $x);
        }

        return [$x, $y, '1', self::mul($x, $y)];
    }

    /** @param string[] $p */
    private static function encode(array $p): string
    {
        $zi = self::pow($p[2], bcsub(self::P, '2', 0));
        $x = self::mul($p[0], $zi);
        $enc = self::bytes(self::mul($p[1], $zi));
        $enc[31] = chr(ord($enc[31]) | (((int)bcmod($x, '2', 0)) << 7));

        return $enc;
    }

    /**
     * Point addition on the twisted Edwards curve (unified: also doubles)
     *
     * @param string[] $p
     * @param string[] $q
     * @return string[]
     */
    private static function add(array $p, array $q): array
    {
        $a = self::mul(self::sub($p[1], $p[0]), self::sub($q[1], $q[0]));
        $b = self::mul(self::mod(bcadd($p[1], $p[0], 0)), self::mod(bcadd($q[1], $q[0], 0)));
        $c = self::mul(self::mul($p[3], $q[3]), self::mod(bcmul('2', self::D, 0)));
        $d = self::mul(bcmul('2', $p[2], 0), $q[2]);
        $e = self::sub($b, $a);
        $f = self::sub($d, $c);
        $g = self::mod(bcadd($d, $c, 0));
        $h = self::mod(bcadd($b, $a, 0));

        return [self::mul($e, $f), self::mul($g, $h), self::mul($f, $g), self::mul($e, $h)];
    }

    /**
     * [n]P by double-and-add
     *
     * @param string[] $p
     * @return string[]
     */
    private static function multiply(array $p, string $n): array
    {
        $r = ['0', '1', '1', '0'];
        foreach (str_split(self::binary($n)) as $bit) {
            $r = self::add($r, $r);
            if ($bit === '1') {
                $r = self::add($r, $p);
            }
        }

        return $r;
    }

    private static function binary(string $n): string
    {
        $bits = '';
        while ($n !== '0') {
            $bits = bcmod($n, '2', 0) . $bits;
            $n = bcdiv($n, '2', 0);
        }

        return $bits === '' ? '0' : $bits;
    }
}
