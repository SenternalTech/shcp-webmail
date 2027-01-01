#!/usr/bin/env php
<?php
declare(strict_types=1);

// Reviewed substitutions (inputs.json): net_socket for its licence, the others for their upstream fixes.
const WM_SUBSTITUTIONS = ['net_socket', 'html5', 'guzzle', 'psr7', 'carddav_guzzle', 'carddav_psr7', 'carddav_promises'];

// Offline assembly only. Packaging additionally requires the source audit and
// a manifest signature from the separate release authority.
function wm_json(string $path): array
{
    return json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
}

function wm_write_json(string $path, array $data): void
{
    if (file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false) {
        throw new RuntimeException('Cannot write build metadata');
    }
}

function wm_directory(string $path): void
{
    if (!is_dir($path) && !mkdir($path, 0755, true)) {
        throw new RuntimeException('Cannot create build directory');
    }
}

function wm_unpack(string $archive, string $destination, array $input): void
{
    if (hash_file('sha256', $archive) !== $input['sha256']) {
        throw new RuntimeException('Input digest mismatch: ' . basename($archive));
    }
    $tar = new PharData($archive);
    $resolvedArchive = realpath($archive);
    if ($resolvedArchive === false || is_link($archive)) {
        throw new RuntimeException('Archive input is not a regular resolved file');
    }
    $base = 'phar://' . $resolvedArchive . '/';
    $members = new RecursiveIteratorIterator($tar, RecursiveIteratorIterator::SELF_FIRST);
    foreach ($members as $entry) {
        $path = $entry->getPathname();
        if (!str_starts_with($path, $base)) {
            throw new RuntimeException('Archive member identity mismatch');
        }
        $name = substr($path, strlen($base));
        $parts = explode('/', $name);
        // This release deliberately retains the existing 1.6 document-root
        // routing. The optional alternate public_html tree consists largely
        // of symlinks and is neither served nor packaged (SC-723).
        if (preg_match('/\Aroundcubemail-1\.6\.[0-9]+\z/', $input['prefix']) === 1
            && $parts[0] === $input['prefix'] && ($parts[1] ?? '') === 'public_html') {
            continue;
        }
        if ($parts[0] !== $input['prefix'] || in_array('..', $parts, true)
            || in_array('.', $parts, true) || str_contains($name, '\\')
            || $entry->isLink() || (!$entry->isFile() && !$entry->isDir())) {
            throw new RuntimeException('Unsafe archive member');
        }
        array_shift($parts);
        if (!$parts) {
            if (!$entry->isDir()) {
                throw new RuntimeException('Archive root is not a directory');
            }
            continue;
        }
        $target = $destination . '/' . implode('/', $parts);
        if ($entry->isDir()) {
            wm_directory($target);
            continue;
        }
        wm_directory(dirname($target));
        $source = fopen($path, 'rb');
        $output = fopen($target, 'xb');
        if (!$source || !$output || stream_copy_to_stream($source, $output) === false) {
            throw new RuntimeException('Archive extraction failed');
        }
        fclose($source);
        fclose($output);
        chmod($target, $entry->getPerms() & 0111 ? 0755 : 0644);
    }
}

function wm_inventory(string $directory): array
{
    $result = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $entry) {
        if ($entry->isLink() || (!$entry->isDir() && !$entry->isFile())) {
            throw new RuntimeException('Payload contains a link or special file');
        }
        if ($entry->isFile()) {
            $name = substr($entry->getPathname(), strlen($directory) + 1);
            $result[$name] = ['sha256' => hash_file('sha256', $entry->getPathname()),
                'mode' => sprintf('%04o', $entry->getPerms() & 0777), 'size' => $entry->getSize()];
        }
    }
    ksort($result);
    return $result;
}

function wm_copy_plugin(string $root, string $name, string $destination): void
{
    $source = "$root/plugins/$name";
    if (!is_file("$source/LICENSE")) {
        throw new RuntimeException('Plugin license absent: ' . $name);
    }
    foreach (wm_inventory($source) as $file => $metadata) {
        if (preg_match('~(^|/)\.|(^|/)(vendor|node_modules)(/|$)~', $file)
            || (!in_array(pathinfo($file, PATHINFO_EXTENSION), ['php', 'inc', 'json', 'sql', 'js', 'css', 'md'], true) && $file !== 'LICENSE')) {
            throw new RuntimeException('Unclassified plugin input: ' . $file);
        }
        wm_directory(dirname("$destination/$name/$file"));
        if (!copy("$source/$file", "$destination/$name/$file")) {
            throw new RuntimeException('Plugin copy failed');
        }
        chmod("$destination/$name/$file", 0644);
    }
}

function wm_process(array $command, string $cwd): void
{
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $cwd);
    if (!is_resource($process) || proc_close($process) !== 0) {
        throw new RuntimeException('Build command failed');
    }
}

// Removes ordinary files only; the verified extraction rejected links and
// special entries.
function wm_remove_tree(string $path): void
{
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($path);
}

// Rewrites the payload's Composer metadata, which the source audit reads to
// decide what ships. Exactly one entry must match, or the input set changed.
function wm_installed_package(string $payload, string $package, ?callable $edit): void
{
    $path = "$payload/vendor/composer/installed.json";
    $installed = wm_json($path);
    $matches = array_keys(array_filter($installed['packages'], fn($entry) => $entry['name'] === $package));
    if (count($matches) !== 1) {
        throw new RuntimeException('Composer metadata does not identify ' . $package);
    }
    if ($edit === null) {
        array_splice($installed['packages'], $matches[0], 1);
    } else {
        $installed['packages'][$matches[0]] = $edit($installed['packages'][$matches[0]]);
    }
    wm_write_json($path, $installed);
}

/**
 * Composer's runtime record (vendor/composer/installed.php) names the same version as
 * installed.json, so a substituted package must not keep reporting the version it replaced.
 */
function wm_installed_version(string $payload, array $input): void
{
    $path = "$payload/vendor/composer/installed.php";
    $text = is_file($path) ? file_get_contents($path) : false;
    if ($text === false) {
        throw new RuntimeException('Composer runtime metadata is absent');
    }
    $pattern = '/(\n {8}' . preg_quote(var_export($input['package'], true), '/') . ' => array\(\n'
        . ' {12}\'pretty_version\' => )\'([^\']*)\'(,\n {12}\'version\' => )\'[^\']*\'(,\n {12}\'reference\' => )\'[0-9a-f]{40}\'/';
    if (preg_match_all($pattern, $text, $found) !== 1 || $found[2][0] !== $input['replaces']) {
        throw new RuntimeException('Composer runtime metadata does not identify ' . $input['package'] . '@' . $input['replaces']);
    }
    $normalized = ltrim($input['version'], 'v') . '.0';
    $text = preg_replace_callback($pattern, fn(array $m): string => $m[1] . var_export($input['version'], true)
        . $m[3] . var_export($normalized, true) . $m[4] . var_export($input['reference'], true), $text);
    if (file_put_contents($path, $text) === false) {
        throw new RuntimeException('Cannot write Composer runtime metadata');
    }
}

/**
 * The payload also ships the Composer records upstream built it from: composer.lock, and
 * composer.json where it requires the package directly. Nothing loads by them (Roundcube
 * reads the lock only for the plugin list on its About page), but a scanner does, so a
 * substituted package must not keep reporting the version it replaced. Only the package's
 * own lock entry and requirement change; the lock's content-hash stays as upstream shipped
 * it, already stale in the complete tarball. Both files are checked before either is written.
 */
function wm_composer_records(string $payload, array $input): void
{
    $lockPath = "$payload/composer.lock";
    $jsonPath = "$payload/composer.json";
    $lockText = is_file($lockPath) ? file_get_contents($lockPath) : false;
    $jsonText = is_file($jsonPath) ? file_get_contents($jsonPath) : false;
    if ($lockText === false || $jsonText === false) {
        throw new RuntimeException('Composer records are absent');
    }
    $lock = json_decode($lockText, false, 512, JSON_THROW_ON_ERROR);
    $matches = array_keys(array_filter($lock->packages ?? [], fn($entry) => ($entry->name ?? null) === $input['package']));
    if (count($matches) !== 1) {
        throw new RuntimeException('composer.lock does not identify ' . $input['package']);
    }
    $entry = $lock->packages[$matches[0]];
    if ($entry->version !== $input['replaces']) {
        throw new RuntimeException('composer.lock does not identify ' . $input['package'] . '@' . $input['replaces']);
    }
    $entry->version = $input['version'];
    $entry->dist->url = str_replace($entry->dist->reference, $input['reference'], $entry->dist->url);
    $entry->source->reference = $entry->dist->reference = $input['reference'];
    $entry->time = $input['time'];
    $entry->license = $input['license'];

    $pattern = '/(\n\s*' . preg_quote(json_encode($input['package'], JSON_UNESCAPED_SLASHES), '/') . ': )"[^"]*"/';
    $direct = preg_match_all($pattern, $jsonText);
    $declared = json_decode($jsonText, true, 512, JSON_THROW_ON_ERROR);
    $required = isset($declared['require'][$input['package']]) || isset($declared['require-dev'][$input['package']]);
    if ($direct > 1 || ($required && $direct !== 1)) {
        throw new RuntimeException('composer.json does not name ' . $input['package'] . ' exactly once in the expected form');
    }
    if ($direct === 1) {
        [$major, $minor] = explode('.', ltrim($input['version'], 'v'));
        $jsonText = preg_replace($pattern, '${1}"~' . $major . '.' . $minor . '.0"', $jsonText);
        json_decode($jsonText, false, 512, JSON_THROW_ON_ERROR);
    }
    $lockText = json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    if (file_put_contents($lockPath, $lockText) === false || file_put_contents($jsonPath, $jsonText) === false) {
        throw new RuntimeException('Cannot write Composer records');
    }
}

function wm_substitute_package(string $inputs, string $output, string $payload, array $input): void
{
    $target = "$payload/{$input['path']}";
    // The tree whose vendor directory holds the package: Roundcube itself, or a plugin that brings its own.
    $vendored = "/vendor/{$input['package']}";
    if (!str_ends_with($target, $vendored)) {
        throw new RuntimeException('Substitution path is not a vendored package: ' . $input['path']);
    }
    $tree = substr($target, 0, -strlen($vendored));
    wm_installed_package($tree, $input['package'], function (array $entry) use ($input): array {
        if ($entry['version'] !== $input['replaces']) {
            throw new RuntimeException('Substitution no longer matches upstream: ' . $input['package'] . '@' . $entry['version']);
        }
        $entry['version'] = $input['version'];
        $entry['version_normalized'] = ltrim($input['version'], 'v') . '.0';
        $entry['dist']['url'] = str_replace($entry['dist']['reference'], $input['reference'], $entry['dist']['url']);
        $entry['source']['reference'] = $entry['dist']['reference'] = $input['reference'];
        $entry['time'] = $input['time'];
        $entry['license'] = $input['license'];
        return $entry;
    });
    wm_installed_version($tree, $input);
    // rcmcarddav ships no composer.lock, and its composer.json requires none of these packages.
    if ($tree === $payload || is_file("$tree/composer.lock")) {
        wm_composer_records($tree, $input);
    }
    $scratch = "$output/substitute";
    wm_directory($scratch);
    wm_unpack("$inputs/{$input['file']}", $scratch, $input);
    wm_remove_tree($target);
    foreach ($input['files'] as $file) {
        wm_directory(dirname("$target/$file"));
        if (!is_file("$scratch/$file") || !copy("$scratch/$file", "$target/$file")) {
            throw new RuntimeException('Substitute file absent: ' . $file);
        }
        chmod("$target/$file", 0644);
    }
    wm_remove_tree($scratch);
}

function wm_omit(string $payload, string $component, array $omission): void
{
    // An exact path: one directory or one file, never a pattern.
    $target = "$payload/{$omission['path']}";
    if (is_dir($target)) {
        wm_remove_tree($target);
    } elseif (!is_file($target) || !unlink($target)) {
        throw new RuntimeException('Omitted component is not in the upstream payload: ' . $component);
    }
    if (isset($omission['package'])) {
        wm_installed_package($payload, $omission['package'], null);
    }
}

/**
 * The reviewed patch series: one "TARGET PATCH" per line, TARGET a payload-relative
 * directory the patch applies in ("." is the Roundcube tree itself). Every patch, core or
 * plugin, needs an inputs.json "patches" entry with its reason, upstream reference, removal
 * condition, test and the dates it changed, and must add a WM_CHANGE_NOTICE line to each file
 * it changes (GPL-2.0 section 2(a)); JSON cannot carry one, so SHCP-CHANGES.md names it.
 *
 * @return list<array{0: string, 1: string}>
 */
function wm_patch_series(string $series, array $lock): array
{
    if (!is_file($series)) {
        throw new RuntimeException('Reviewed patch series is absent');
    }
    $entries = [];
    foreach (file($series, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (str_starts_with($line, '#')) { continue; }
        if (!preg_match('#^(\.|[a-z0-9_]+(?:/[a-z0-9_]+)*) ([A-Za-z0-9_.-]+\.patch)$#D', $line, $m)) {
            throw new RuntimeException('Invalid patch series');
        }
        [, $target, $patch] = $m;
        $meta = $lock['patches'][$patch] ?? null;
        foreach (['reason', 'upstream', 'remove_when', 'test', 'changed'] as $field) {
            if (!is_array($meta) || !is_string($meta[$field] ?? null) || trim($meta[$field]) === '') {
                throw new RuntimeException("Patch $patch lacks its $field in inputs.json");
            }
        }
        wm_patch_notices(dirname($series) . "/$patch");
        $entries[] = [$target, $patch];
    }
    return $entries;
}

const WM_CHANGE_NOTICE = 'SHCP change notice:';

/** @return list<string> the files the patch changes */
function wm_patch_notices(string $patch): array
{
    $text = is_file($patch) ? file_get_contents($patch) : false;
    if ($text === false) {
        throw new RuntimeException('Patch ' . basename($patch) . ' is absent');
    }
    $files = [];
    $file = null;
    foreach (explode("\n", $text) as $line) {
        if (preg_match('#^\+\+\+ b/(\S+)#', $line, $m)) {
            $file = $m[1];
            $files[$file] ??= false;
        } elseif ($file !== null && str_starts_with($line, '+') && str_contains($line, WM_CHANGE_NOTICE)) {
            $files[$file] = true;
        }
    }
    if ($files === []) {
        throw new RuntimeException('Patch ' . basename($patch) . ' changes no file');
    }
    foreach ($files as $file => $noticed) {
        if (!$noticed && !str_ends_with($file, '.json')) {
            throw new RuntimeException('Patch ' . basename($patch) . " gives $file no change notice");
        }
    }
    return array_keys($files);
}

/** The work-level notice that the payload is modified, and where (GPL-3.0 section 5(a)). */
function wm_changes_notice(string $patches, array $series, array $lock): string
{
    $text = "# Changes Senternal LLC made to this distribution\n\n"
        . "shcp-webmail conveys Roundcube and rcmcarddav modified as listed below: patches, substituted and omitted components, and packaging. Each patched file that can hold a comment also carries an \"" . WM_CHANGE_NOTICE . "\" line.\n";
    foreach ($series as [$target, $patch]) {
        $meta = $lock['patches'][$patch];
        $prefix = $target === '.' ? '' : "$target/";
        $files = array_map(fn(string $file) => "`$prefix$file`", wm_patch_notices("$patches/$patch"));
        $text .= "\n## $patch\n\nChanged: {$meta['changed']}\n\nFiles: " . implode(', ', $files) . "\n\n{$meta['reason']}\n";
    }
    $text .= "\n## Substituted packages\n";
    foreach (WM_SUBSTITUTIONS as $substitute) {
        $meta = $lock[$substitute];
        $text .= "\n- `{$meta['package']}` {$meta['replaces']} is replaced by {$meta['version']} in `{$meta['path']}`, and Composer's records name the new version. {$meta['reason']} Upstream: {$meta['upstream']}. Removed when: {$meta['remove_when']}.\n";
    }
    $text .= "\n## Omitted components\n";
    foreach ($lock['omit'] as $component => $omission) {
        $text .= "\n- `{$omission['path']}` ($component) is not shipped. {$omission['reason']}\n";
    }
    return $text . "\n## Packaging\n\n"
        . "- `installer/` and `public_html/` are not shipped.\n"
        . "- `config/config.inc.php` and the `config.inc.php` of the carddav, shcp_dav, password, enigma and managesieve plugins only load the server's files under `/etc/shcp-roundcube/`.\n"
        . "- The MIT plugins `shcp_sso`, `shcp_password`, `shcp_dav` and `shcp_editor_clean` are added, and `plugins/password/drivers/shcp.php` loads shcp_password's driver.\n";
}

function wm_assemble(string $inputs, string $output): void
{
    if (posix_geteuid() === 0) {
        throw new RuntimeException('Build as an unprivileged user');
    }
    $root = dirname(__DIR__);
    $lock = wm_json(__DIR__ . '/inputs.json');
    if (file_exists($output) || is_link($output)) {
        throw new RuntimeException('Output must not already exist');
    }
    wm_directory($output);
    $payload = "$output/payload";
    wm_directory($payload);
    wm_unpack("$inputs/{$lock['roundcube']['file']}", $payload, $lock['roundcube']);
    wm_directory("$payload/plugins/carddav");
    wm_unpack("$inputs/{$lock['carddav']['file']}", "$payload/plugins/carddav", $lock['carddav']);
    $series = wm_patch_series(__DIR__ . '/patches/series', $lock);
    foreach ($series as [$target, $patch]) {
        wm_process(['git', 'apply', '--check', __DIR__ . '/patches/' . $patch], "$payload/$target");
        wm_process(['git', 'apply', __DIR__ . '/patches/' . $patch], "$payload/$target");
    }
    file_put_contents("$payload/SHCP-CHANGES.md", wm_changes_notice(__DIR__ . '/patches', $series, $lock));
    foreach (WM_SUBSTITUTIONS as $substitute) {
        wm_substitute_package($inputs, $output, $payload, $lock[$substitute]);
    }
    foreach ($lock['omit'] as $component => $omission) {
        wm_omit($payload, $component, $omission);
    }
    foreach (['shcp_sso', 'shcp_password', 'shcp_dav', 'shcp_editor_clean'] as $plugin) {
        wm_copy_plugin($root, $plugin, "$payload/plugins");
    }
    // Loaded, not copied: shcp_sso uses the same class, and either plugin may come first.
    file_put_contents("$payload/plugins/password/drivers/shcp.php",
        "<?php\n// SPDX-License-Identifier: MIT\nrequire_once __DIR__ . '/../../shcp_password/shcp.php';\n");
    copy("$payload/plugins/shcp_password/LICENSE", "$payload/plugins/password/drivers/shcp.LICENSE");
    $loaders = ['config/config.inc.php' => 'config.inc.php'];
    foreach (['carddav', 'shcp_dav', 'password', 'enigma', 'managesieve'] as $plugin) {
        $loaders["plugins/$plugin/config.inc.php"] = "plugins/$plugin.inc.php";
    }
    foreach ($loaders as $file => $external) {
        file_put_contents("$payload/$file", "<?php\nrequire '/etc/shcp-roundcube/$external';\n");
    }
    // The upstream installer is not served.
    wm_remove_tree("$payload/installer");
    wm_write_json("$output/payload-manifest.json", ['format' => 1, 'release_id' => $lock['release_id'],
        'roundcube_version' => $lock['version'], 'carddav_version' => '5.1.5',
        'protocols' => ['panel_dav' => 1, 'installer_webmail' => 1, 'updater_webmail' => 1],
        'php' => ['minimum' => '8.5', 'extensions' => ['ctype', 'dom', 'fileinfo', 'filter', 'gd', 'iconv', 'intl', 'json', 'mbstring', 'openssl', 'pdo_sqlite', 'session', 'sodium', 'xml', 'zip']],
        'files' => wm_inventory($payload)]);
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        if ($argc !== 3 || !($inputs = realpath($argv[1])) || $argv[2][0] !== '/') {
            throw new RuntimeException('usage: assemble.php INPUT_DIRECTORY ABSOLUTE_OUTPUT_DIRECTORY');
        }
        wm_assemble($inputs, $argv[2]);
    } catch (Throwable $error) {
        fwrite(STDERR, 'Assembly refused: ' . $error->getMessage() . "\n");
        exit(1);
    }
}
