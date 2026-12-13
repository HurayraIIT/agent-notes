<?php

declare(strict_types=1);

/**
 * Streams a .zip of every note owned by $userId, one Markdown file per note with its metadata as
 * YAML front matter. The caller passes the id of the signed-in Member — never a request parameter —
 * and the single query below is the only data source, so nothing of another user's can get in.
 */
function user_notes_export(int $userId): never
{
    // All of them: list_notes() caps at 200, and the busiest account already has more than that.
    // ponytail: one buffered query; the largest account is ~6 MB of markdown. Iterate by id if that ever grows 50x.
    $stmt = db()->prepare(
        'SELECT slug, title, filename, content, size_bytes, views, created_at, updated_at
         FROM notes WHERE user_id = ? ORDER BY created_at, id'
    );
    $stmt->execute([$userId]);
    $notes = $stmt->fetchAll();
    if (!$notes) {
        redirect('/dashboard');
    }

    $tmp = tempnam(sys_get_temp_dir(), 'an-export-');
    if ($tmp === false) {
        error_log('user_notes_export: cannot create temp file');
        text_response('Export failed. Please try again.', status: 500);
    }
    register_shutdown_function(fn() => is_file($tmp) && unlink($tmp)); // runs even if the client aborts
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        error_log('user_notes_export: cannot open temp zip');
        text_response('Export failed. Please try again.', status: 500);
    }

    $used = [];
    foreach ($notes as $note) {
        $name = export_entry_name($note, $used);
        $zip->addFromString($name, export_note_markdown($note));
        $zip->setMtimeName($name, (int) strtotime($note['updated_at'] . ' UTC'));
    }
    if (!$zip->close()) {
        error_log('user_notes_export: zip close failed');
        text_response('Export failed. Please try again.', status: 500);
    }

    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="agent-notes-export-' . gmdate('Y-m-d') . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: no-store, private'); // personal data: never cache in a shared proxy
    readfile($tmp);
    exit;
}

/**
 * A flat, collision-free entry name: "<filename>.md", or "<filename>-<slug>.md" when an earlier note
 * took that name. Both parts are re-sanitised to [A-Za-z0-9-], so no entry can carry "../" or "/".
 * $used is keyed lowercase so names stay distinct on case-insensitive filesystems too.
 */
function export_entry_name(array $note, array &$used): string
{
    $base = preg_replace('/[^a-z0-9-]+/', '', strtolower((string) $note['filename'])) ?: 'note';
    $slug = preg_replace('/[^A-Za-z0-9-]+/', '', (string) $note['slug']);
    $name = $base . '.md';
    for ($n = 1; isset($used[strtolower($name)]); $n++) {
        $name = $base . '-' . $slug . ($n > 1 ? '-' . $n : '') . '.md';
    }
    $used[strtolower($name)] = true;
    return $name;
}

/** The note's markdown, prefixed with YAML front matter carrying its URL and metadata. */
function export_note_markdown(array $note): string
{
    $iso = fn(string $v) => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($v . ' UTC')); // DB datetimes are UTC
    // json_encode yields a valid YAML double-quoted scalar, so any title (quotes, colons, "---") stays inert.
    $quote = fn(string $v) => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return "---\n"
        . 'title: ' . $quote($note['title']) . "\n"
        . 'url: ' . $quote(note_url($note['slug'])) . "\n"
        . 'slug: ' . $quote($note['slug']) . "\n"
        . 'filename: ' . $quote($note['filename'] . '.md') . "\n"
        . 'created_at: ' . $iso($note['created_at']) . "\n"
        . 'updated_at: ' . $iso($note['updated_at']) . "\n"
        . 'views: ' . (int) $note['views'] . "\n"
        . 'size_bytes: ' . (int) $note['size_bytes'] . "\n"
        . "---\n\n"
        . $note['content'];
}

/** Streams a mysqldump of the app database as a .sql download (admin only). */
function admin_db_export(): never
{
    $candidates = array_filter([
        env('MYSQLDUMP_PATH'),
        trim((string) shell_exec('command -v mysqldump 2>/dev/null')),
        '/usr/local/mysql/bin/mysqldump',
        '/usr/bin/mysqldump',
        '/opt/homebrew/bin/mysqldump',
    ]);
    $bin = null;
    foreach ($candidates as $candidate) {
        if (is_executable($candidate)) {
            $bin = $candidate;
            break;
        }
    }
    if (!$bin) {
        redirect('/admin?export_error=' . rawurlencode('mysqldump binary not found. Set MYSQLDUMP_PATH in .env.'));
    }

    $cmd = sprintf(
        '%s --host=%s --port=%s --user=%s --single-transaction --no-tablespaces %s 2>&1',
        escapeshellcmd($bin),
        escapeshellarg(env('DB_HOST', '127.0.0.1')),
        escapeshellarg(env('DB_PORT', '3306')),
        escapeshellarg(env('DB_USERNAME', 'root')),
        escapeshellarg(env('DB_DATABASE', 'agent_notes'))
    );

    // password via env var, not argv (argv is visible in process lists)
    putenv('MYSQL_PWD=' . env('DB_PASSWORD', ''));
    exec($cmd, $lines, $exit);
    putenv('MYSQL_PWD');

    if ($exit !== 0) {
        error_log('admin_db_export failed: ' . implode("\n", array_slice($lines, 0, 5)));
        redirect('/admin?export_error=' . rawurlencode('Export failed — check the server logs.'));
    }

    header('Content-Type: application/sql');
    header('Content-Disposition: attachment; filename="' . env('DB_DATABASE', 'agent_notes') . '-' . date('Ymd-His') . '.sql"');
    echo implode("\n", $lines) . "\n";
    exit;
}
