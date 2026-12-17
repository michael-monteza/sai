<?php
declare(strict_types=1);
/** Software bill of materials for a release: php tools/sbom.php > sbom-2.4.0.json (CycloneDX 1.5, PHP packages from composer.lock plus the browser libraries loaded from CDNs). */
require __DIR__ . '/../app/bootstrap.php';
$lock = json_decode((string)file_get_contents(SAIP_ROOT . '/composer.lock'), true) ?: [];
$c = [];
foreach ($lock['packages'] ?? [] as $p) $c[] = ['type' => 'library', 'name' => $p['name'], 'version' => ltrim((string)$p['version'], 'v'), 'purl' => 'pkg:composer/' . $p['name'] . '@' . ltrim((string)$p['version'], 'v'), 'licenses' => array_map(static fn ($l) => ['license' => ['id' => $l]], $p['license'] ?? [])];
foreach ([['bootstrap', '5.3.3', 'MIT', 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3'], ['chart.js', '4.4.3', 'MIT', 'https://cdn.jsdelivr.net/npm/chart.js@4.4.3'], ['font-awesome', '6.4.0', 'CC-BY-4.0 AND OFL-1.1 AND MIT', 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0'], ['poppins (font)', 'n/a', 'OFL-1.1', 'https://fonts.googleapis.com']] as [$n, $v, $l, $u])
    $c[] = ['type' => 'library', 'name' => $n, 'version' => $v, 'licenses' => [['expression' => $l]], 'externalReferences' => [['type' => 'distribution', 'url' => $u]], 'properties' => [['name' => 'delivery', 'value' => 'loaded by the browser from a third-party CDN']]];
echo json_encode(['bomFormat' => 'CycloneDX', 'specVersion' => '1.5', 'version' => 1, 'metadata' => ['timestamp' => gmdate('c'), 'component' => ['type' => 'application', 'name' => 'Argus', 'version' => \Saip\Installer::version()]], 'components' => $c], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
