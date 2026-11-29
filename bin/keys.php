<?php
/**
 * Token signing key management.
 *
 *   php bin/keys.php show            list the signing keys and print the value for Build_Customer_Release.bat
 *   php bin/keys.php new <kid>       create a STANDBY key (e.g. k2) - not used for signing until you switch to it
 *   php bin/keys.php promote <kid>   make a standby key the signing key (stored in settings; config.php stays as is)
 *   php bin/keys.php retire <kid>    stop trusting a key that is no longer active (listed so app builds drop it)
 *
 * Rotation order: new -> ship app builds that trust the new key -> promote -> later retire the old key.
 *
 * Recommended once, right after installation: create a standby key, build the customer workbook with BOTH keys
 * (the "show" output), and keep the standby private key offline. If the active key is ever lost or leaked, set
 * 'signing_kid' in config/config.php to the standby kid: every workbook already sold trusts it, no reinstall needed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/app/bootstrap.php';

use GeckoX\Crypto;

$cmd = $argv[1] ?? 'show';
try {
    if ($cmd === 'new') {
        $kid = (string) ($argv[2] ?? '');
        if (!preg_match('/^[A-Za-z0-9]{1,16}$/', $kid)) {
            throw new RuntimeException('Give the new key an ID of letters/digits, e.g.: php bin/keys.php new k2');
        }
        Crypto::generateSigningKey($kid);
        echo "Standby key '$kid' created in storage/keys. It is NOT used for signing until signing_kid is changed.\n\n";
        $cmd = 'show';
    }
    if ($cmd === 'promote' || $cmd === 'retire') {
        $kid = (string) ($argv[2] ?? '');
        if (!is_file(Crypto::keyDir() . '/signing-' . $kid . '.pem')) {
            throw new RuntimeException("No key '$kid' in storage/keys.");
        }
        $retired = array_values(array_filter(explode(',', GeckoX\Util::setting('signing_kids_retired', ''))));
        if ($cmd === 'promote') {
            if (in_array($kid, $retired, true)) {
                throw new RuntimeException("Key '$kid' is retired and cannot sign again.");
            }
            if (!in_array('--yes', $argv, true)) {
                throw new RuntimeException("Only promote '$kid' after app builds that trust it have shipped. Re-run with --yes to confirm.");
            }
            $previous = Crypto::signingKid();
            GeckoX\Util::saveSetting('signing_kid_active', $kid);
            GeckoX\Util::security('warning', 'keys.promoted', ['kid' => $kid, 'previous' => $previous]);
            echo "Key '$kid' now signs every new token (v1 and v2). '$previous' keeps verifying until you retire it.\n";
            exit(0);
        }
        if ($kid === Crypto::signingKid()) {
            throw new RuntimeException("Key '$kid' is the active signing key. Promote another key first.");
        }
        if (!in_array($kid, $retired, true)) {
            $retired[] = $kid;
            GeckoX\Util::saveSetting('signing_kids_retired', implode(',', $retired));
        }
        GeckoX\Util::security('warning', 'keys.retired', ['kid' => $kid]);
        echo "Key '$kid' is retired: it will never sign again. Remove it from the trusted keys of the next app builds.\n";
        exit(0);
    }
    if ($cmd !== 'show') {
        throw new RuntimeException('Unknown command. Use: show | new <kid> | promote <kid> --yes | retire <kid>');
    }
    $active = Crypto::signingKid();
    $all = [];
    foreach (glob(Crypto::keyDir() . '/signing-*.pem') ?: [] as $f) {
        $kid = substr(basename($f, '.pem'), 8);
        $info = Crypto::publicKeyInfo($kid);
        $isRetired = in_array($kid, explode(',', GeckoX\Util::setting('signing_kids_retired', '')), true);
        echo ($kid === $active ? '* ' : '  ') . $kid . ($kid === $active ? '  (active - signs tokens)' : ($isRetired ? '  (retired - not trusted)' : '  (standby)')) . "\n";
        if (!$isRetired) {
            $all[$kid] = $kid . ':' . $info['xy_b64u'];     // retired keys are left out of the trusted list
        }
    }
    if (!isset($all[$active])) {
        throw new RuntimeException("The active key '$active' (config.php signing_kid) is missing from storage/keys.");
    }
    // active key first, then the others
    $line = $all[$active];
    foreach ($all as $k => $v) {
        if ($k !== $active) {
            $line .= ';' . $v;
        }
    }
    echo "\nTrusted keys, active first (PSEM: Build_Customer_Release.bat; server apps: GECKOX_LICENSE_KEYS):\n$line\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
