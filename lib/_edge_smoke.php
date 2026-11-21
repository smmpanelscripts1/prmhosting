<?php

require_once __DIR__ . '/EdgeRouter.php';

$cmd = $argv[1] ?? 'expand';
if ($cmd === 'expand') {
    echo implode(',', \PrmHosting\EdgeRouter::expandHosts('ornek.com', ['ornek.net'], true));
    exit(0);
}
if ($cmd === 'status') {
    echo json_encode(\PrmHosting\EdgeRouter::status());
    exit(0);
}
if ($cmd === 'write') {
    $d = \PrmHosting\EdgeRouter::confDir();
    echo (is_dir($d) ? 'DIR_OK' : 'DIR_BAD') . ' ' . (is_writable($d) ? 'WRITABLE' : 'RO');
    exit(0);
}
fwrite(STDERR, "unknown\n");
exit(1);
