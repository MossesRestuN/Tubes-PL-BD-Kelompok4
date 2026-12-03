<?php
// Pemakaian: php buat_hash.php passwordnya
$pw = $argv[1] ?? null;
if ($pw === null) {
    exit("Pemakaian: php buat_hash.php <password>\n");
}
echo password_hash($pw, PASSWORD_DEFAULT) . "\n";