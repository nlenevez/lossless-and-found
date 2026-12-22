<?php
declare(strict_types=1);

// Print a new libsodium secretbox key (raw bytes) for config/secret.key.
// Usage: php bin/keygen.php > config/secret.key && chmod 0400 config/secret.key

if (posix_isatty(STDOUT)) {
    fwrite(STDERR, "Refusing to print a key to a terminal; redirect to config/secret.key\n");
    exit(1);
}
echo sodium_crypto_secretbox_keygen();
