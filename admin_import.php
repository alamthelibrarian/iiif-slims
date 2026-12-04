<?php
/**
 * Bibliography menu: create a record from another institution's IIIF manifest.
 * Included by admin/plugin_container.php.
 */
defined('INDEX_AUTH') or die('Direct access not allowed!');

require LIB . 'ip_based_access.inc.php';
do_checkIP('smc');
do_checkIP('smc-bibliography');
require SB . 'admin/default/session.inc.php';
require SB . 'admin/default/session_check.inc.php';
require_once SIMBIO . 'simbio_DB/simbio_dbop.inc.php';
require_once MDLBS . 'system/biblio_indexer.inc.php';
require_once __DIR__ . '/src/ManifestImporter.php';

if (!utility::havePrivilege('bibliography', 'r') || !utility::havePrivilege('bibliography', 'w')) {
    die('<div class="errorBox">' . __('You are not authorized to view this section') . '</div>');
}

(function ($dbs) {
    $e = function ($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    };
    $config = is_file(__DIR__ . '/config.php') ? (array) require __DIR__ . '/config.php' : [];
    $hosts = IiifExternalManifest::hosts($config);
    $action = $_SERVER['PHP_SELF'] . '?' . http_build_query(['mod' => $_GET['mod'] ?? '', 'id' => $_GET['id'] ?? '']);
    if (empty($_SESSION['iiif_import_token'])) $_SESSION['iiif_import_token'] = bin2hex(random_bytes(16));
    $token = $_SESSION['iiif_import_token'];

    $input = function (string $name, int $limit = 5000) {
        $value = $_POST[$name] ?? '';
        return is_string($value) ? mb_substr(trim(strip_tags($value)), 0, $limit) : '';
    };

    $step = $input('iiifStep');
    $url = $input('manifestUrl', 2000);
    $error = '';
    $record = null;
    $saved = null;

    try {
        if ($step !== '' && !hash_equals($token, $input('iiifToken'))) {
            throw new RuntimeException('The form has expired. Please try again.');
        }
        if ($step === 'preview') {
            // The pasted JSON is a fallback for servers that cannot reach the other institution.
            $json = is_string($_POST['manifestJson'] ?? null) ? trim($_POST['manifestJson']) : '';
            if (IiifExternalManifest::pick([$url], $hosts) === null) {
                throw new RuntimeException('Use an https manifest address on one of the allowed hosts.');
            }
            $manifest = $json !== '' ? IiifManifestImporter::decode($json) : IiifManifestImporter::fetch($url, $hosts);
            $record = IiifManifestImporter::map($manifest);
        }
        if ($step === 'save') {
            $url = IiifExternalManifest::pick([$url], $hosts);
            if ($url === null) throw new RuntimeException('The manifest address is not allowed.');
            $title = $input('title', 2000);
            if ($title === '') throw new RuntimeException('The title cannot be empty.');

            $duplicate = $dbs->query("SELECT ba.biblio_id FROM files AS f
                INNER JOIN biblio_attachment AS ba ON ba.file_id = f.file_id
                INNER JOIN biblio AS b ON b.biblio_id = ba.biblio_id
                WHERE f.file_url = '" . $dbs->escape_string($url) . "' LIMIT 1");
            if ($duplicate && ($row = $duplicate->fetch_row())) {
                throw new RuntimeException('This manifest is already attached to record ' . $row[0] . '.');
            }

            $pdo = \SLiMS\DB::getInstance();
            $insert = function (string $table, array $data) use ($pdo) {
                $statement = $pdo->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($data)) . ')
                    VALUES (' . implode(', ', array_fill(0, count($data), '?')) . ')');
                if (!$statement->execute(array_values($data))) throw new RuntimeException('Saving to ' . $table . ' failed.');
                return (int) $pdo->lastInsertId();
            };
            $now = date('Y-m-d H:i:s');
            $publisher = $input('publisher', 100);
            $language = $input('language', 5);

            $biblioId = $insert('biblio', [
                'gmd_id' => (int) $input('gmd') ?: null,
                'title' => $title,
                'publisher_id' => $publisher === '' ? null : utility::getID($dbs, 'mst_publisher', 'publisher_id', 'publisher_name', $publisher),
                'publish_year' => $input('year', 20),
                'language_id' => $language === '' ? null : $language,
                'notes' => $input('notes', 20000),
                'opac_hide' => $input('hide') === '1' ? 1 : 0,
                'promoted' => 0,
                'frequency_id' => 0,
                'uid' => (int) $_SESSION['uid'],
                'input_date' => $now,
                'last_update' => $now,
            ]);

            $level = 1;
            foreach (array_unique(array_filter(array_map('trim', explode(';', $input('author', 1000))))) as $name) {
                $authorId = utility::getID($dbs, 'mst_author', 'author_id', 'author_name', mb_substr($name, 0, 100));
                if ($authorId) $insert('biblio_author', ['biblio_id' => $biblioId, 'author_id' => $authorId, 'level' => $level]);
                $level = 2;
            }

            $fileId = $insert('files', [
                'file_title' => 'IIIF manifest',
                'file_name' => $url,
                'file_url' => $url,
                'mime_type' => 'text/uri-list',
                'uploader_id' => (int) $_SESSION['uid'],
                'input_date' => $now,
                'last_update' => $now,
            ]);
            $insert('biblio_attachment', ['biblio_id' => $biblioId, 'file_id' => $fileId, 'access_type' => 'public']);

            $indexer = new biblio_indexer($dbs);
            $indexer->makeIndex($biblioId);
            $indexer->makeIndexWord($biblioId);
            writeLog('staff', $_SESSION['uid'], 'bibliography', $_SESSION['realname'] . ' imported a IIIF manifest as biblio_id (' . $biblioId . ')');
            $saved = $biblioId;
            $url = '';
        }
    } catch (Throwable $exception) {
        $error = $exception->getMessage();
    }

    $hidden = function (string $step) use ($e, $token) {
        return '<input type="hidden" name="iiifStep" value="' . $e($step) . '"><input type="hidden" name="iiifToken" value="' . $e($token) . '">';
    };

    echo '<div class="menuBox"><div class="menuBoxInner biblioIcon"><div class="per_title"><h2>Import IIIF manifest</h2></div></div></div>';
    echo '<div class="p-3">';
    if (!$hosts) {
        echo '<div class="alert alert-warning">No allowed hosts. Set <code>external_hosts</code> in the plugin\'s config.php.</div></div>';
        return;
    }
    if ($error !== '') echo '<div class="alert alert-danger">' . $e($error) . '</div>';
    if ($saved) {
        $link = SWB . 'index.php?p=show_detail&id=' . $saved;
        echo '<div class="alert alert-success">Saved as record ' . $saved . '. <a class="notAJAX" target="_blank" href="' . $e($link) . '">Open in OPAC</a></div>';
    }

    // After a failed save, keep what the librarian typed.
    if ($step === 'save' && $error !== '') {
        $record = ['metadata' => []];
        foreach (['title', 'author', 'publisher', 'year', 'language', 'notes'] as $field) $record[$field] = $input($field, 20000);
        $url = $input('manifestUrl', 2000);
    }

    if ($record === null) {
        echo '<form class="submitViaAJAX" method="post" action="' . $e($action) . '">' . $hidden('preview')
            . '<div class="form-group"><label>Manifest address</label><input type="url" name="manifestUrl" class="form-control" required value="' . $e($url) . '">'
            . '<small class="form-text text-muted">Allowed hosts: ' . $e(implode(', ', $hosts)) . '</small></div>'
            . '<div class="form-group"><label>Manifest JSON (optional)</label><textarea name="manifestJson" class="form-control" rows="3"></textarea>'
            . '<small class="form-text text-muted">Paste it only if this server cannot download the address.</small></div>'
            . '<button type="submit" class="btn btn-primary">Preview</button></form></div>';
        return;
    }

    $text = function (string $name, string $label) use ($e, $record) {
        return '<div class="form-group"><label>' . $e($label) . '</label><input type="text" name="' . $name . '" class="form-control" value="' . $e($record[$name]) . '"></div>';
    };
    $options = function (string $sql, string $selected, array $match = []) use ($dbs, $e) {
        $html = '';
        $result = $dbs->query($sql);
        while ($result && ($row = $result->fetch_row())) {
            $isSelected = (string) $row[0] === $selected
                || array_intersect($match, [strtolower($row[0]), strtolower($row[1])]);
            $html .= '<option value="' . $e($row[0]) . '"' . ($isSelected ? ' selected' : '') . '>' . $e($row[1]) . '</option>';
        }
        return $html;
    };
    $language = strtolower($record['language']);
    $match = $language === '' ? [] : [$language];
    if (in_array($language, ['indonesian', 'ind', 'id'], true)) $match = ['indonesian', 'indonesia', 'ind', 'id'];

    echo '<div class="alert alert-info">Check every field before saving. Confirm that you may show this material, and credit its owner.</div>';
    echo '<form class="submitViaAJAX" method="post" action="' . $e($action) . '">' . $hidden('save')
        . '<input type="hidden" name="manifestUrl" value="' . $e($url) . '">'
        . '<p><strong>Manifest:</strong> ' . $e($url) . '</p>'
        . $text('title', 'Title') . $text('author', 'Authors (separate with ;)') . $text('publisher', 'Publisher') . $text('year', 'Year')
        . '<div class="form-group"><label>Language</label><select name="language" class="form-control"><option value="">-</option>'
        . $options('SELECT language_id, language_name FROM mst_language ORDER BY language_name', $step === 'save' ? $record['language'] : '', $match)
        . '</select></div>'
        . '<div class="form-group"><label>GMD</label><select name="gmd" class="form-control">'
        . $options('SELECT gmd_id, gmd_name FROM mst_gmd ORDER BY gmd_name', $input('gmd'), $step === 'save' ? [] : ['text'])
        . '</select></div>'
        . '<div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="6">' . $e($record['notes']) . '</textarea></div>'
        . '<div class="form-group"><label><input type="checkbox" name="hide" value="1"' . ($input('hide') === '1' ? ' checked' : '') . '> Hide from OPAC</label></div>'
        . '<button type="submit" class="btn btn-primary">Save record</button></form>';
    if ($record['metadata']) {
        echo '<h5 class="mt-4">Metadata in the manifest</h5><table class="table table-sm">';
        foreach ($record['metadata'] as [$label, $value]) echo '<tr><th>' . $e($label) . '</th><td>' . $e($value) . '</td></tr>';
        echo '</table>';
    }
    echo '</div>';
})($dbs);
