#!/usr/bin/env php
<?php
declare(strict_types=1);
require __DIR__ . '/source-audit.php';
require __DIR__ . '/corresponding-source.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "PASS $message\n";
}
function rejected(callable $operation, string $message): void
{
    try { $operation(); } catch (Throwable $error) { echo "PASS $message\n"; return; }
    throw new RuntimeException('Unexpected acceptance: ' . $message);
}

$tmp = sys_get_temp_dir() . '/shcp-distribution-test-' . bin2hex(random_bytes(8));
mkdir($tmp, 0700);
try {
    $archive = new PharData("$tmp/input.tar");
    $archive->addFromString('release/index.php', '<?php echo "fixture";');
    $archive->compress(Phar::GZ);
    unset($archive);
    $input = ['prefix' => 'release', 'sha256' => hash_file('sha256', "$tmp/input.tar.gz")];
    mkdir("$tmp/payload");
    rejected(fn() => wm_unpack("$tmp/input.tar.gz", "$tmp/payload", ['prefix' => 'release', 'sha256' => str_repeat('0', 64)]), 'changed input digest is rejected');
    check(count(scandir("$tmp/payload")) === 2, 'digest rejection precedes extraction');
    wm_unpack("$tmp/input.tar.gz", "$tmp/payload", $input);
    $before = wm_inventory("$tmp/payload");
    check(array_keys($before) === ['index.php'], 'valid archive produces only expected member');
    file_put_contents("$tmp/payload/index.php", 'changed bytes');
    check(wm_inventory("$tmp/payload") !== $before, 'payload inventory detects changed content');
    symlink("$tmp/input.tar", "$tmp/payload/link");
    rejected(fn() => wm_inventory("$tmp/payload"), 'payload links are rejected');
    unlink("$tmp/payload/link");
    wm_write_json("$tmp/source-lock.json", ['format' => 1, 'components' => []]);
    rejected(fn() => wm_source_audit("$tmp/payload", "$tmp/source-lock.json", $tmp, "$tmp/sources.json"), 'missing component classification blocks source audit');
    check(!file_exists("$tmp/sources.json"), 'failed audit emits no success inventory');

    $omitted = wm_json(__DIR__ . '/inputs.json')['omit'];
    $langs = $omitted['asset/tinymce-langs@5.10.9']['path'];
    mkdir("$tmp/omit/$langs", 0755, true);
    mkdir("$tmp/omit/vendor/composer", 0755, true);
    file_put_contents("$tmp/omit/$langs/de.js", 'unlicensed');
    $metadata = "$tmp/omit/vendor/composer/installed.json";
    $package = fn(string $name, string $version, string $license) => ['name' => $name, 'version' => $version,
        'source' => ['reference' => 'old'], 'dist' => ['url' => 'https://example.invalid/old', 'reference' => 'old'],
        'license' => [$license]];
    $rtf = $package('roundcube/rtf-html-php', 'v2.2', 'GPL-2.0');
    $stale = $package('pear/net_socket', 'v1.2.2', 'PHP License');
    wm_write_json($metadata, ['packages' => [$stale]]);
    rejected(fn() => wm_components("$tmp/omit"), 'omitted asset still on disk blocks the inventory');
    unlink("$tmp/omit/$langs/de.js");
    rmdir("$tmp/omit/$langs");
    check(!array_intersect_key(wm_components("$tmp/omit"), $omitted), 'omitted components leave the inventory');
    wm_write_json($metadata, ['packages' => [$stale, $rtf]]);
    rejected(fn() => wm_components("$tmp/omit"), 'omitted package still in Composer metadata blocks the inventory');
    wm_installed_package("$tmp/omit", 'roundcube/rtf-html-php', null);
    check(wm_json($metadata)['packages'] === [$stale], 'omission removes exactly the Composer entry');
    wm_write_json($metadata, ['packages' => [$stale, $stale]]);
    rejected(fn() => wm_installed_package("$tmp/omit", 'pear/net_socket', fn($entry) => $entry), 'Composer edit refuses an ambiguous package');
    wm_write_json($metadata, ['packages' => [$stale]]);
    $socket = wm_json(__DIR__ . '/inputs.json')['net_socket'];
    rejected(fn() => wm_substitute_package($tmp, $tmp, "$tmp/omit", ['replaces' => 'v1.2.3'] + $socket), 'substitution refuses an unexpected upstream version');
    check(wm_json($metadata)['packages'] === [$stale], 'refused substitution leaves Composer metadata unchanged');

    $html5 = wm_json(__DIR__ . '/inputs.json')['html5'];
    check($html5['package'] === 'masterminds/html5' && version_compare($html5['version'], '2.15.1', '>='),
        'html5 is substituted by 2.15.1 or later');
    check(in_array('src/HTML5.php', $html5['files'], true) && in_array('LICENSE.txt', $html5['files'], true),
        'the html5 substitute ships its parser and its licence');
    $runtime = "$tmp/omit/vendor/composer/installed.php";
    $entry = fn(string $name, string $pretty, string $normalized, string $reference) => "        '$name' => array(\n"
        . "            'pretty_version' => '$pretty',\n            'version' => '$normalized',\n"
        . "            'reference' => '$reference',\n            'type' => 'library',\n"
        . "            'install_path' => __DIR__ . '/../$name',\n            'aliases' => array(),\n"
        . "            'dev_requirement' => false,\n        ),\n";
    $old = str_repeat('8', 40);
    $other = $entry('masterminds/html5-extra', '2.7.6', '2.7.6.0', str_repeat('9', 40));
    $before = "<?php return array(\n    'versions' => array(\n" . $entry('masterminds/html5', '2.7.6', '2.7.6.0', $old) . $other . "    ),\n);\n";
    file_put_contents($runtime, $before);
    wm_installed_version("$tmp/omit", $html5);
    $versions = (require $runtime)['versions'];
    check($versions['masterminds/html5']['pretty_version'] === $html5['version']
        && $versions['masterminds/html5']['version'] === $html5['version'] . '.0'
        && $versions['masterminds/html5']['reference'] === $html5['reference'],
        'installed.php names the substituted version and reference');
    check($versions['masterminds/html5-extra']['pretty_version'] === '2.7.6'
        && str_replace($entry('masterminds/html5', $html5['version'], $html5['version'] . '.0', $html5['reference']),
            $entry('masterminds/html5', '2.7.6', '2.7.6.0', $old), file_get_contents($runtime)) === $before,
        'installed.php changes only the substituted package, and only its version and reference');
    file_put_contents($runtime, $before);
    rejected(fn() => wm_installed_version("$tmp/omit", ['replaces' => '2.7.5'] + $html5), 'installed.php refuses an unexpected upstream version');
    check(file_get_contents($runtime) === $before, 'refused installed.php edit leaves it unchanged');
    rejected(fn() => wm_installed_version("$tmp/omit", ['package' => 'masterminds/absent'] + $html5), 'installed.php refuses a package it does not list');
    unlink($runtime);
    rejected(fn() => wm_installed_version("$tmp/omit", $html5), 'a payload without installed.php is refused');

    // composer.lock / composer.json: the records a scanner reads follow the substitution.
    $lockEntry = fn(string $name, string $version, string $reference) => ['name' => $name, 'version' => $version,
        'source' => ['type' => 'git', 'url' => "https://github.com/$name.git", 'reference' => $reference],
        'dist' => ['type' => 'zip', 'url' => "https://api.github.com/repos/$name/zipball/$reference", 'reference' => $reference, 'shasum' => ''],
        'require' => ['php' => '>=5.3'], 'type' => 'library', 'autoload' => ['psr-4' => ['X\\' => 'src']],
        'time' => '2022-08-18T16:18:26+00:00', 'license' => ['MIT'], 'description' => 'Ünïcode/slash kept'];
    $lockDoc = ['_readme' => ['x'], 'content-hash' => 'stale', 'packages' => [$lockEntry('masterminds/html5', '2.7.6', $old),
        $lockEntry('masterminds/html5-extra', '2.7.6', str_repeat('9', 40))], 'packages-dev' => [], 'aliases' => [],
        'stability-flags' => new stdClass(), 'platform' => new stdClass()];
    $lockText = json_encode($lockDoc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    $jsonText = "{\n    \"require\": {\n        \"php\": \">=7.3.0\",\n        \"masterminds/html5\": \"~2.7.0\",\n        \"masterminds/html5-extra\": \"~2.7.0\"\n    }\n}\n";
    file_put_contents("$tmp/omit/composer.lock", $lockText);
    file_put_contents("$tmp/omit/composer.json", $jsonText);
    wm_composer_records("$tmp/omit", $html5);
    $after = json_decode(file_get_contents("$tmp/omit/composer.lock"), true);
    $want = $lockEntry('masterminds/html5', $html5['version'], $html5['reference']);
    $want['time'] = $html5['time'];
    $want['license'] = $html5['license'];
    check($after['packages'][0] === $want, 'composer.lock names the substituted version, reference, time and licence');
    $restored = $after;
    $restored['packages'][0] = $lockDoc['packages'][0];
    check(json_encode($restored, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
        === str_replace(['"stability-flags": {}', '"platform": {}'], ['"stability-flags": []', '"platform": []'], $lockText),
        'composer.lock changes only the substituted entry');
    check(str_contains(file_get_contents("$tmp/omit/composer.lock"), '"stability-flags": {}')
        && str_contains(file_get_contents("$tmp/omit/composer.lock"), 'Ünïcode/slash'),
        'composer.lock keeps its empty objects, unicode and slashes as written');
    [$major, $minor] = explode('.', $html5['version']);
    check(file_get_contents("$tmp/omit/composer.json") === str_replace('"masterminds/html5": "~2.7.0"',
        "\"masterminds/html5\": \"~$major.$minor.0\"", $jsonText), 'composer.json requires the substituted release, nothing else changes');
    file_put_contents("$tmp/omit/composer.lock", $lockText);
    file_put_contents("$tmp/omit/composer.json", $jsonText);
    rejected(fn() => wm_composer_records("$tmp/omit", ['replaces' => '2.7.5'] + $html5), 'composer.lock refuses an unexpected upstream version');
    rejected(fn() => wm_composer_records("$tmp/omit", ['package' => 'masterminds/absent'] + $html5), 'composer.lock refuses a package it does not list');
    check(file_get_contents("$tmp/omit/composer.lock") === $lockText && file_get_contents("$tmp/omit/composer.json") === $jsonText,
        'refused Composer record edits leave both files unchanged');
    $socketLock = $lockDoc;
    $socketLock['packages'][] = ['license' => ['PHP License']] + $lockEntry('pear/net_socket', $socket['replaces'], str_repeat('7', 40));
    file_put_contents("$tmp/omit/composer.lock", json_encode($socketLock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    wm_composer_records("$tmp/omit", $socket);
    check(file_get_contents("$tmp/omit/composer.json") === $jsonText
        && json_decode(file_get_contents("$tmp/omit/composer.lock"), true)['packages'][2]['version'] === $socket['version'],
        'a package composer.json does not require directly changes only the lock');
    check($socket['license'] !== ['PHP License']
        && json_decode(file_get_contents("$tmp/omit/composer.lock"), true)['packages'][2]['license'] === $socket['license'],
        'composer.lock takes the substitute licence in place of upstream\'s');
    $twice = $lockDoc;
    $twice['packages'][] = $lockDoc['packages'][0];
    $twiceText = json_encode($twice, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    file_put_contents("$tmp/omit/composer.lock", $twiceText);
    file_put_contents("$tmp/omit/composer.json", $jsonText);
    rejected(fn() => wm_composer_records("$tmp/omit", $html5), 'composer.lock refuses a package it lists twice');
    check(file_get_contents("$tmp/omit/composer.lock") === $twiceText, 'refused duplicate leaves composer.lock unchanged');
    file_put_contents("$tmp/omit/composer.lock", $lockText);
    $jsonTwice = str_replace('"masterminds/html5-extra": "~2.7.0"', '"masterminds/html5-extra": "~2.7.0"' . "\n    },\n    \"require-dev\": {\n        \"masterminds/html5\": \"~2.7.0\"", $jsonText);
    foreach (['listed twice' => $jsonTwice, 'in a form the rewrite cannot find' => str_replace('"masterminds/html5": "~2.7.0"', '"masterminds/html5":"~2.7.0"', $jsonText)] as $case => $text) {
        file_put_contents("$tmp/omit/composer.json", $text);
        rejected(fn() => wm_composer_records("$tmp/omit", $html5), "composer.json refuses the package $case");
        check(file_get_contents("$tmp/omit/composer.lock") === $lockText && file_get_contents("$tmp/omit/composer.json") === $text,
            "refused composer.json ($case) leaves both files unchanged");
    }
    unlink("$tmp/omit/composer.lock");
    rejected(fn() => wm_composer_records("$tmp/omit", $html5), 'a payload without composer.lock is refused');
    unlink("$tmp/omit/composer.json");

    // A plugin that brings its own vendor directory: only its tree changes.
    $inputs = wm_json(__DIR__ . '/inputs.json');
    foreach (['guzzle', 'psr7'] as $name) {
        $same = ['path' => 0, 'replaces' => 0, 'reason' => 0, 'remove_when' => 0];
        check(array_diff_key($inputs[$name], $same) === array_diff_key($inputs["carddav_$name"], $same), "both vendor directories get the same $name");
    }
    $archive = new PharData("$tmp/guzzle.tar");
    $archive->addFromString('guzzle-new/src/Client.php', '<?php // new');
    $archive->compress(Phar::GZ);
    unset($archive);
    $guzzle = ['file' => 'guzzle.tar.gz', 'sha256' => hash_file('sha256', "$tmp/guzzle.tar.gz"), 'prefix' => 'guzzle-new',
        'files' => ['src/Client.php']] + $inputs['carddav_guzzle'];
    foreach (['two' => $inputs['guzzle']['replaces'], 'two/plugins/carddav' => $guzzle['replaces']] as $tree => $version) {
        mkdir("$tmp/$tree/vendor/composer", 0755, true);
        mkdir("$tmp/$tree/vendor/guzzlehttp/guzzle/src", 0755, true);
        file_put_contents("$tmp/$tree/vendor/guzzlehttp/guzzle/src/Client.php", "<?php // $version");
        wm_write_json("$tmp/$tree/vendor/composer/installed.json", ['packages' => [$package('guzzlehttp/guzzle', $version, 'MIT')]]);
        file_put_contents("$tmp/$tree/vendor/composer/installed.php", "<?php return array(\n    'versions' => array(\n"
            . $entry('guzzlehttp/guzzle', $version, "$version.0", $old) . "    ),\n);\n");
    }
    $own = fn() => array_filter(wm_inventory("$tmp/two"), fn(string $file) => !str_starts_with($file, 'plugins/'), ARRAY_FILTER_USE_KEY);
    $before = $own();
    wm_substitute_package($tmp, $tmp, "$tmp/two", $guzzle);
    check($own() === $before, 'a substitution in a plugin leaves Roundcube\'s own vendor directory alone');
    $vendor = "$tmp/two/plugins/carddav/vendor";
    check(wm_json("$vendor/composer/installed.json")['packages'][0]['version'] === $guzzle['version']
        && (require "$vendor/composer/installed.php")['versions']['guzzlehttp/guzzle']['pretty_version'] === $guzzle['version']
        && file_get_contents("$vendor/guzzlehttp/guzzle/src/Client.php") === '<?php // new',
        'a substitution in a plugin updates that plugin\'s files and Composer records');
    rejected(fn() => wm_substitute_package($tmp, $tmp, "$tmp/two", ['path' => 'plugins/carddav/guzzle'] + $guzzle), 'a path outside a vendor directory is refused');
    rejected(fn() => wm_substitute_package($tmp, $tmp, "$tmp/two", ['path' => $inputs['guzzle']['path'], 'replaces' => $inputs['guzzle']['replaces']] + $guzzle),
        'Roundcube\'s own tree still needs its composer.lock');

    file_put_contents("$tmp/member", "deterministic bytes\n");
    $members = ['webmail-1.6.19-shcp.1/member' => "$tmp/member"];
    wm_write_source_archive("$tmp/one.tar.gz", $members, 1789776000);
    wm_write_source_archive("$tmp/two.tar.gz", $members, 1789776000);
    check(hash_file('sha256', "$tmp/one.tar.gz") === hash_file('sha256', "$tmp/two.tar.gz"), 'source archive is reproducible');
    $source = new PharData("$tmp/one.tar.gz");
    check((string)$source['webmail-1.6.19-shcp.1/member']->getContent() === "deterministic bytes\n", 'source archive contains exact bytes');
    file_put_contents("$tmp/tool", "#!/bin/sh\n");
    chmod("$tmp/tool", 0755);
    wm_write_source_archive("$tmp/modes.tar.gz", ['release/member' => "$tmp/member", 'release/tool' => "$tmp/tool"], 1789776000);
    $modes = new PharData("$tmp/modes.tar.gz");
    check(($modes['release/tool']->getPerms() & 0777) === 0755 && ($modes['release/member']->getPerms() & 0777) === 0644, 'source archive keeps the executable bit and nothing else');
    unset($modes);
    rejected(fn() => wm_write_source_archive("$tmp/unsafe.tar.gz", ['../escape' => "$tmp/member"], 1789776000), 'source archive rejects unsafe paths');
    symlink("$tmp/member", "$tmp/source-link");
    rejected(fn() => wm_write_source_archive("$tmp/link.tar.gz", ['release/link' => "$tmp/source-link"], 1789776000), 'source archive rejects links');
    unlink("$tmp/source-link");

    mkdir("$tmp/reviewed/distribution", 0777, true);
    mkdir("$tmp/reviewed/plugins/shcp_sso", 0777, true);
    file_put_contents("$tmp/reviewed/distribution/build.php", "reviewed\n");
    file_put_contents("$tmp/reviewed/plugins/shcp_sso/plugin.php", "reviewed\n");
    exec('git -C ' . escapeshellarg("$tmp/reviewed") . ' init -q');
    exec('git -C ' . escapeshellarg("$tmp/reviewed") . ' add distribution plugins');
    exec('git -C ' . escapeshellarg("$tmp/reviewed")
        . ' -c user.name=Test -c user.email=test@example.invalid commit -qm reviewed');
    $reviewed = wm_reviewed_git_files("$tmp/reviewed", ['distribution', 'plugins/shcp_sso']);
    check(array_keys($reviewed) === ['distribution/build.php', 'plugins/shcp_sso/plugin.php'], 'source recipes are selected from Git tracked files');
    file_put_contents("$tmp/reviewed/distribution/credentials.env", "secret\n");
    rejected(fn() => wm_reviewed_git_files("$tmp/reviewed", ['distribution', 'plugins/shcp_sso']), 'untracked relevant source input blocks archive creation');
    unlink("$tmp/reviewed/distribution/credentials.env");
    file_put_contents("$tmp/reviewed/plugins/shcp_sso/plugin.php", "dirty\n");
    rejected(fn() => wm_reviewed_git_files("$tmp/reviewed", ['distribution', 'plugins/shcp_sso']), 'dirty reviewed source input blocks archive creation');

    $releaseId = 'webmail-1.6.19-shcp.1';
    $filename = wm_source_filename($releaseId);
    check($filename === 'webmail-1.6.19-shcp.1-source.tar.gz', 'source filename uses the full downstream release id');
    $locator = ['format' => 1, 'release_id' => $releaseId, 'package_name' => 'shcp-webmail',
        'version' => '1.6.19', 'revision' => 1, 'source_date_epoch' => 1789776000,
        'payload_manifest_sha256' => str_repeat('b', 64), 'source_inventory_sha256' => str_repeat('c', 64),
        'source_lock_sha256' => str_repeat('d', 64), 'git_commit' => str_repeat('e', 40), 'packages' => [], 'source' => [
        'url' => WM_SOURCE_ORIGIN . "/$releaseId/$filename", 'filename' => $filename,
        'sha256' => str_repeat('a', 64), 'size' => 1]];
    wm_validate_locator($locator);
    check(true, 'canonical source locator is accepted');
    $locator['source']['url'] = 'https://example.invalid/' . $filename;
    rejected(fn() => wm_validate_locator($locator), 'noncanonical source URL is rejected');
    $locator['source']['url'] = WM_SOURCE_ORIGIN . "/$releaseId/$filename";
    $locator['release_id'] = 'webmail-1.6.19-shcp.2';
    rejected(fn() => wm_validate_locator($locator), 'release mismatch is rejected');
    $locator['release_id'] = $releaseId;
    $locator['revision'] = '1';
    rejected(fn() => wm_validate_locator($locator), 'non-integer revision is rejected');
    $locator['revision'] = 1;
    $locator['unexpected'] = true;
    rejected(fn() => wm_validate_locator($locator), 'unknown top-level release metadata is rejected');
    unset($locator['unexpected']);
    $locator['source']['unexpected'] = true;
    rejected(fn() => wm_validate_locator($locator), 'unknown source metadata is rejected');

    // The patch series: every patch is admitted only with its reason, upstream reference,
    // removal condition and test, gives each file it changes a change notice, and no
    // target escapes the payload.
    $lock = wm_json(__DIR__ . '/inputs.json');
    $series = wm_patch_series(__DIR__ . '/patches/series', $lock);
    check(in_array(['.', 'elastic-viewport-allow-zoom.patch'], $series, true), 'the elastic viewport patch applies to the Roundcube tree');
    check(in_array(['plugins/carddav', 'rcmcarddav-5.1.5-shcp.patch'], $series, true), 'the CardDAV patch still applies in its plugin');
    foreach ($series as [$target, $patch]) {
        check(is_file(__DIR__ . "/patches/$patch"), "series names an existing patch: $patch");
    }
    $bare = $lock;
    unset($bare['patches']['elastic-viewport-allow-zoom.patch']['remove_when']);
    rejected(fn() => wm_patch_series(__DIR__ . '/patches/series', $bare), 'a core patch without its removal condition is refused');
    $bare = $lock;
    unset($bare['patches']['rcmcarddav-5.1.5-shcp.patch']);
    rejected(fn() => wm_patch_series(__DIR__ . '/patches/series', $bare), 'a plugin patch without its inputs.json entry is refused');
    $bare = $lock;
    unset($bare['patches']['rcmcarddav-5.1.5-shcp.patch']['test']);
    rejected(fn() => wm_patch_series(__DIR__ . '/patches/series', $bare), 'a plugin patch without its test is refused');
    $bare = $lock;
    unset($bare['patches']['elastic-viewport-allow-zoom.patch']['changed']);
    rejected(fn() => wm_patch_series(__DIR__ . '/patches/series', $bare), 'a patch without the dates it changed is refused');
    foreach (['src/A.php' => false, 'meta.json' => true] as $file => $admitted) {
        file_put_contents("$tmp/x.patch", "--- a/$file\n+++ b/$file\n@@ -1 +1,2 @@\n x\n+y\n");
        file_put_contents("$tmp/series-notice", "plugins/x x.patch\n");
        $probe = fn() => wm_patch_series("$tmp/series-notice", ['patches' => ['x.patch' => ['reason' => 'r', 'upstream' => 'u', 'remove_when' => 'w', 'test' => 't', 'changed' => 'd']]]);
        $admitted ? check($probe() === [['plugins/x', 'x.patch']], "a JSON-only patch needs no in-file notice: $file") : rejected($probe, "a patched file without its change notice is refused: $file");
    }
    $changes = wm_changes_notice(__DIR__ . '/patches', $series, $lock);
    check(str_contains($changes, '`skins/elastic/meta.json`') && str_contains($changes, 'Changed: 2026-10-24'), 'SHCP-CHANGES.md names the elastic JSON file and its date');
    check(str_contains($changes, '`plugins/carddav/src/Config.php`'), 'SHCP-CHANGES.md names plugin files from the payload root');
    foreach (['net_socket', 'html5'] as $substitute) {
        check(str_contains($changes, "`{$lock[$substitute]['package']}` {$lock[$substitute]['replaces']} is replaced by {$lock[$substitute]['version']}"), "SHCP-CHANGES.md names the $substitute substitution");
    }
    foreach ($lock['omit'] as $component => $omission) {
        check(str_contains($changes, "`{$omission['path']}` ($component) is not shipped"), "SHCP-CHANGES.md names the omission of $component");
    }
    check(str_contains($changes, '`installer/` and `public_html/` are not shipped'), 'SHCP-CHANGES.md names the trees the payload drops');

    // Hand-vendored scripts are inventoried while they ship, and a changed one stops the build.
    $bundled = wm_json(__DIR__ . '/inputs.json')['bundled'];
    $jqueryui = array_key_first($bundled['asset/jqueryui@1.13.2']['files']);
    mkdir(dirname("$tmp/omit/$jqueryui"), 0755, true);
    file_put_contents("$tmp/omit/$jqueryui", 'jQuery UI, another build');
    rejected(fn() => wm_components("$tmp/omit"), 'a changed bundled script blocks the inventory');
    unlink("$tmp/omit/$jqueryui");
    check(!array_intersect_key(wm_components("$tmp/omit"), $bundled), 'a bundled script that does not ship is not inventoried');
    foreach ($bundled as $id => $bundle) {
        check($bundle['files'] !== [] && array_is_list($bundle['license']) && $bundle['license'] !== [], "$id names its files and licences");
    }

    // An omission names one directory or one file, exactly.
    mkdir("$tmp/single/js", 0755, true);
    file_put_contents("$tmp/single/js/used.js", 'used');
    file_put_contents("$tmp/single/js/unused.js", 'unused');
    wm_omit("$tmp/single", 'asset/unused@1', ['path' => 'js/unused.js']);
    check(scandir("$tmp/single/js") === ['.', '..', 'used.js'], 'an omitted file is removed and its neighbour stays');
    rejected(fn() => wm_omit("$tmp/single", 'asset/unused@1', ['path' => 'js/unused.js']), 'an omitted file that is not in the input stops the build');
    rejected(fn() => wm_omit("$tmp/single", 'asset/unused@1', ['path' => 'js/*.js']), 'an omission is not a pattern');
    check(is_file("$tmp/single/js/used.js"), 'a refused omission removes nothing');
    $tagedit = $omitted['asset/tagedit@roundcube-1.6.22']['path'];
    file_put_contents("$tmp/omit/$tagedit", 'still here');
    rejected(fn() => wm_components("$tmp/omit"), 'an omitted file still on disk blocks the inventory');
    unlink("$tmp/omit/$tagedit");
    foreach (['../etc x.patch', '/tmp x.patch', 'plugins/../.. x.patch', 'x.patch', '. ../x.patch'] as $n => $line) {
        file_put_contents("$tmp/series-$n", "$line\n");
        rejected(fn() => wm_patch_series("$tmp/series-$n", $lock), "invalid series line is refused: $line");
    }
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($tmp);
}
