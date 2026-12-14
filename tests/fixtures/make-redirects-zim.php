<?php

// Generator for tests/fixtures/redirects.zim, a minimal format-6.1 archive of
// redirect edge cases (nested paths, chains, characters that need escaping).
// Its zimdump output (zim-tools 3.2.0) is the reference for
// ZimArchive::extract() redirect pages. Not part of the test suite:
//   php tests/fixtures/make-redirects-zim.php tests/fixtures/redirects.zim
// COLLIDE=1 builds tests/fixtures/collisions.zim (_exceptions/ handling).
// Set ALLCHARS=1 to build the one-redirect-per-ASCII-char variant used to
// derive the escaping rules.
$content = ['a/b/target.html' => 'T', 'top' => 'TOP', 'x y%&é.html' => 'SPECIAL', 'dir/index' => 'D'];
$redirects = [
    'a/c/r1' => 'a/b/target.html', 'r2' => 'a/b/target.html', 'a/r3' => 'top',
    'r4' => 'x y%&é.html', 'r5' => 'r2', 'deep/er/r6' => 'deep/target-missing-dir', 'q"<>' => 'top',
    'a/b/r7' => 'a/b/target.html',
];
$redirects['deep/er/r6'] = 'dir/index';
if (getenv('COLLIDE')) {
    // file 'a' blocks directory 'a/': a/b and the redirect page a/r are
    // parked in _exceptions/ (tests/fixtures/collisions.zim)
    // 'd/' ends in '/', so it cannot be a file and is parked too
    $content = ['a' => 'A', 'a/b' => 'AB', 'top' => 'T', 'd/' => 'DIR'];
    $redirects = ['a/r' => 'top', 'r' => 'a/b', 'x/y' => 'a/b', 'rd' => 'd/'];
}
if (getenv('ALLCHARS')) {
    // one target per printable ASCII char (except '/'), each with a redirect
    $content = ['top' => 'TOP']; $redirects = [];
    foreach (range(0x21, 0x7E) as $c) {
        if ($c === 0x2F) continue;
        $t = 't' . chr($c) . 'x';
        $content[$t] = 'X';
        $redirects['r' . sprintf('%02x', $c)] = $t;
    }
    $content['t x'] = 'X'; $redirects['r20'] = 't x';
}
$all = [];
foreach ($content as $p => $_) $all[$p] = 'c';
foreach ($redirects as $p => $_) $all[$p] = 'r';
ksort($all, SORT_STRING);
// title-ordered listing (titles are empty, so path order) for libzim 8
$all["\x7FX:listing/titleOrdered/v1"] = 'c';
$content["\x7FX:listing/titleOrdered/v1"] = pack('V*', ...range(0, count($all) - 2));
$paths = array_keys($all);
$idx = array_flip($paths);
$blobs = array_values(array_intersect_key($content, $all));
$blobNo = []; $i = 0; foreach ($paths as $p) if ($all[$p] === 'c') $blobNo[$p] = $i++;
$ordered = []; foreach ($paths as $p) if ($all[$p] === 'c') $ordered[] = $content[$p];
$off = 4 * (count($ordered) + 1); $tbl = '';
foreach ($ordered as $b) { $tbl .= pack('V', $off); $off += strlen($b); }
$cluster = "\x01" . $tbl . pack('V', $off) . implode('', $ordered);
$dirents = [];
foreach ($paths as $p) {
    $dirents[] = $all[$p] === 'c'
        ? (str_starts_with($p, "\x7FX:") ? pack('vCaVVV', 1, 0, 'X', 0, 0, $blobNo[$p]) . "listing/titleOrdered/v1\0\0" : pack('vCaVVV', 0, 0, 'C', 0, 0, $blobNo[$p]) . "$p\0\0")
        : pack('vCaVV', 0xFFFF, 0, 'C', 0, $idx[$redirects[$p]]) . "$p\0\0";
}
$mime = "text/html\0application/octet-stream+zimlisting\0\0";
$pos = 80 + strlen($mime);
$direntOffsets = []; $area = '';
foreach ($dirents as $d) { $direntOffsets[] = $pos + strlen($area); $area .= $d; }
$clusterPos = $pos + strlen($area);
$dirPtrPos = $clusterPos + strlen($cluster);
$clusterPtrPos = $dirPtrPos + 8 * count($dirents);
$checksumPos = $clusterPtrPos + 8;
$hdr = "ZIM\x04" . pack('vv', 6, 1) . str_repeat("\x11", 16) . pack('VV', count($dirents), 1)
    . pack('PPPP', $dirPtrPos, -1, $clusterPtrPos, 80) . pack('VV', 0xFFFFFFFF, 0xFFFFFFFF) . pack('P', $checksumPos);
$body = $hdr . $mime . $area . $cluster . implode('', array_map(fn ($o) => pack('P', $o), $direntOffsets)) . pack('P', $clusterPos);
file_put_contents($argv[1], $body . md5($body, true));
foreach ($paths as $i => $p) echo "$i C/$p", $all[$p] === 'r' ? " -> {$redirects[$p]}" : '', "\n";
