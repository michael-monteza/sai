<?php
declare(strict_types=1);
/**
 * Creates the Ed25519 key pair for signing licence files. Run once, by whoever issues licences (not on a customer server):
 *   php tools/licence-keygen.php <path-for-the-private-key>
 * The PRIVATE key file stays with the issuer and is never copied to a server or committed. The public key is written to config/licence-public.key
 * (only if that file does not exist yet) and printed, so it can be placed on each server that must verify licence files.
 */
define('SAIP_ROOT', dirname(__DIR__));
$out = $argv[1] ?? null;
if (!$out) { fwrite(STDERR, "Usage: php tools/licence-keygen.php <path-for-the-private-key>\n"); exit(1); }
if (file_exists($out)) { fwrite(STDERR, "$out already exists; it will not be overwritten.\n"); exit(1); }
$kp = sodium_crypto_sign_keypair();
file_put_contents($out, base64_encode(sodium_crypto_sign_secretkey($kp)) . "\n");
@chmod($out, 0600);
$pub = base64_encode(sodium_crypto_sign_publickey($kp));
$pubFile = SAIP_ROOT . '/config/licence-public.key';
if (!file_exists($pubFile)) { file_put_contents($pubFile, $pub . "\n"); echo "Public key written to config/licence-public.key\n"; }
else echo "config/licence-public.key already exists and was left alone.\n";
echo "Private key written to $out - keep it safe and off the servers.\nPublic key: $pub\n";
