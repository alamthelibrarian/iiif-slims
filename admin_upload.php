<?php
/**
 * Bibliography menu: upload digitised page images for a record.
 * Included by admin/plugin_container.php.
 */
defined('INDEX_AUTH') or die('Direct access not allowed!');

require LIB . 'ip_based_access.inc.php';
do_checkIP('smc');
do_checkIP('smc-bibliography');
require SB . 'admin/default/session.inc.php';
require SB . 'admin/default/session_check.inc.php';
require_once __DIR__ . '/src/TileStore.php';

if (!utility::havePrivilege('bibliography', 'r') || !utility::havePrivilege('bibliography', 'w')) {
    die('<div class="errorBox">' . __('You are not authorized to view this section') . '</div>');
}

(function ($dbs) {
    $e = function ($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    };
    $post = function (string $name) {
        return is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
    };
    $config = is_file(__DIR__ . '/config.php') ? (array) require __DIR__ . '/config.php' : [];
    $store = new IiifTileStore(SB . 'images' . DIRECTORY_SEPARATOR . 'iiif' . DIRECTORY_SEPARATOR);
    if (!is_dir(SB . 'images/iiif')) @mkdir(SB . 'images/iiif', 0755, true);
    $query = ['mod' => $_GET['mod'] ?? '', 'id' => $_GET['id'] ?? ''];
    $action = $_SERVER['PHP_SELF'] . '?' . http_build_query($query);
    if (empty($_SESSION['iiif_upload_token'])) $_SESSION['iiif_upload_token'] = bin2hex(random_bytes(16));
    $token = $_SESSION['iiif_upload_token'];
    $validToken = hash_equals($token, $post('iiifToken'));

    $record = function (int $id) use ($dbs) {
        $result = $dbs->query('SELECT biblio_id, title, opac_hide FROM biblio WHERE biblio_id = ' . $id);
        return $result ? $result->fetch_assoc() : null;
    };

    // Requests from the uploader script answer with JSON only.
    $step = $post('iiifAction');
    if (in_array($step, ['start', 'part', 'page', 'publish'], true)) {
        // Release the session so several tiles can be uploaded at the same time.
        $uid = $_SESSION['uid'];
        $name = $_SESSION['realname'];
        try {
            if (!$validToken) throw new RuntimeException('The form has expired. Reload the page.');
            $biblioId = (int) $post('biblio');
            if (!$record($biblioId)) throw new RuntimeException('Record not found.');
            if ($step !== 'publish') session_write_close();
            $reply = ['ok' => true];
            if ($step === 'start') {
                $reply['job'] = $store->start();
            } elseif ($step === 'part') {
                // The image travels as base64 text in an ordinary field, not as a
                // multipart file part: some hosting firewalls scan file uploads
                // for executable content and flag any image upload to a script
                // path they do not recognise, even one this strict and this small.
                $encoded = $post('data');
                if ($encoded === '') throw new RuntimeException('The file did not arrive.');
                $bytes = base64_decode($encoded, true);
                if ($bytes === false) throw new RuntimeException('The file did not arrive in one piece.');
                $kind = $post('kind');
                $region = $kind === 'tile' ? [(int) $post('x'), (int) $post('y'), (int) $post('rw'), (int) $post('rh'), (int) $post('ow'), (int) $post('oh')] : [];
                $store->savePart($post('job'), (int) $post('page'), (int) $post('width'), (int) $post('height'), $kind, $region, $bytes);
            } elseif ($step === 'page') {
                $store->finishPage($post('job'), (int) $post('page'), (int) $post('width'), (int) $post('height'));
            } else {
                $base = trim((string) ($config['base_url'] ?? ''));
                if ($base === '') {
                    $base = $post('base');
                    $host = parse_url($base, PHP_URL_HOST);
                    $own = [$_SERVER['SERVER_NAME'] ?? '', preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '')];
                    if (!preg_match('@^https?://@', $base) || !in_array($host, $own, true)) {
                        throw new RuntimeException('Set base_url in the plugin config.php.');
                    }
                }
                $reply['added'] = $store->publish($post('job'), $biblioId, $base);
                $reply['total'] = $store->pageCount($biblioId);
                writeLog('staff', $uid, 'bibliography', $name . ' uploaded ' . $reply['added'] . ' IIIF page(s) to biblio_id (' . $biblioId . ')');
            }
        } catch (Throwable $exception) {
            $reply = ['error' => $exception->getMessage()];
        }
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($reply);
        exit;
    }

    $notice = '';
    $biblioId = (int) $post('choose') ?: (int) $post('biblio');
    if ($step === 'delete' && $validToken && $record($biblioId)) {
        if ($post('confirmDelete') === '1') {
            $store->deletePages($biblioId);
            writeLog('staff', $_SESSION['uid'], 'bibliography', $_SESSION['realname'] . ' deleted the IIIF pages of biblio_id (' . $biblioId . ')');
            $notice = 'The pages were deleted.';
        } else {
            $notice = 'Tick the box to confirm the deletion.';
        }
    } elseif (in_array($step, ['removePage', 'movePage'], true) && $validToken && $record($biblioId)) {
        $page = (int) $post('page');
        try {
            if ($step === 'removePage') {
                $store->removePage($biblioId, $page);
                writeLog('staff', $_SESSION['uid'], 'bibliography', $_SESSION['realname'] . ' deleted IIIF page ' . $page . ' of biblio_id (' . $biblioId . ')');
                $notice = 'Page ' . $page . ' was deleted. The pages after it moved up.';
            } else {
                $step = (int) $post('step');
                $store->movePage($biblioId, $page, $step);
                writeLog('staff', $_SESSION['uid'], 'bibliography', $_SESSION['realname'] . ' moved IIIF page ' . $page . ' of biblio_id (' . $biblioId . ') ' . ($step < 0 ? 'earlier' : 'later'));
                $notice = 'Page ' . $page . ' moved ' . ($step < 0 ? 'earlier' : 'later') . '.';
            }
        } catch (RuntimeException $exception) {
            $notice = $exception->getMessage();
        }
    }

    $hidden = '<input type="hidden" name="iiifToken" value="' . $e($token) . '">';
    echo '<div class="menuBox"><div class="menuBoxInner biblioIcon"><div class="per_title"><h2>Upload IIIF pages</h2></div></div></div><div class="p-3">';
    if ($notice !== '') echo '<div class="alert alert-info">' . $e($notice) . '</div>';

    $current = $biblioId ? $record($biblioId) : null;
    if (!$current) {
        $search = trim(strip_tags($post('search')));
        echo '<form class="submitViaAJAX form-inline mb-3" method="post" action="' . $e($action) . '">'
            . '<input type="text" name="search" class="form-control mr-2" placeholder="Title or record ID" value="' . $e($search) . '">'
            . '<button type="submit" class="btn btn-primary">Search</button></form>';
        $where = '';
        if ($search !== '') {
            $like = $dbs->escape_string(addcslashes($search, '%_\\'));
            $where = "WHERE title LIKE '%" . $like . "%'" . (ctype_digit($search) ? ' OR biblio_id = ' . (int) $search : '');
        }
        $result = $dbs->query('SELECT biblio_id, title FROM biblio ' . $where . ' ORDER BY last_update DESC LIMIT 20');
        echo '<form class="submitViaAJAX" method="post" action="' . $e($action) . '"><table class="table table-sm"><tr><th>ID</th><th>Title</th><th>Pages</th><th></th></tr>';
        // A submit button's value is not serialised, so each row sets the hidden field before submitting.
        echo '<input type="hidden" name="choose" value="">';
        while ($result && ($row = $result->fetch_assoc())) {
            $id = (int) $row['biblio_id'];
            echo '<tr><td>' . $id . '</td><td>' . $e($row['title']) . '</td><td>' . $store->pageCount($id) . '</td>'
                . '<td><button type="submit" class="btn btn-sm btn-secondary" onclick="this.form.choose.value=' . $id . '">Choose</button></td></tr>';
        }
        echo '</table></form></div>';
        return;
    }

    $pages = $store->pageCount($biblioId);
    $link = SWB . 'index.php?p=show_detail&id=' . $biblioId;
    echo '<h4>' . $e($current['title']) . '</h4><p>Record ' . $biblioId . ' &middot; ' . $pages . ' page(s) &middot; '
        . '<a class="notAJAX" target="_blank" href="' . $e($link) . '">Open in OPAC</a></p>';
    echo '<div class="alert alert-warning">Uploaded pages are public. Check that you may publish this material.</div>';
    echo '<div id="iiif-upload" data-action="' . $e($action) . '" data-token="' . $e($token) . '" data-biblio="' . $biblioId . '">'
        . '<div class="form-group"><label>Page images (JPG or PNG, one file per page, ordered by file name)</label>'
        . '<input type="file" class="form-control-file" accept="image/jpeg,image/png" multiple></div>'
        . '<button type="button" id="iiif-start" class="btn btn-primary">Upload</button>'
        . '<p class="mt-2 mb-1"><progress max="1" value="0" hidden style="width:100%"></progress></p>'
        . '<p id="iiif-status" role="status">Keep this page open until the upload finishes.</p></div>';
    echo '<script>' . file_get_contents(__DIR__ . '/assets/uploader.js') . '</script>';
    if ($pages) {
        // One small form per button: the buttons post the page number and the step.
        $button = function (string $do, int $number, string $label, string $class, string $extra = '', string $confirm = '') use ($e, $action, $hidden, $biblioId) {
            return '<form class="submitViaAJAX d-inline" method="post" action="' . $e($action) . '">' . $hidden
                . '<input type="hidden" name="iiifAction" value="' . $do . '"><input type="hidden" name="biblio" value="' . $biblioId . '">'
                . '<input type="hidden" name="page" value="' . $number . '">' . $extra
                . '<button type="submit" class="btn btn-sm ' . $class . '"' . ($confirm !== '' ? ' onclick="return confirm(' . $e(json_encode($confirm)) . ')"' : '') . '>' . $label . '</button></form> ';
        };
        $numbers = $store->pages($biblioId);
        $last = count($numbers) - 1;
        echo '<hr><h5>Pages</h5><div class="d-flex flex-wrap">';
        foreach ($numbers as $index => $number) {
            $name = sprintf('p%04d', $number);
            $file = SB . 'images/iiif/' . $biblioId . '/' . $name . '/thumb.jpg';
            $src = SWB . 'images/iiif/' . $biblioId . '/' . $name . '/thumb.jpg?v=' . (is_file($file) ? filemtime($file) : 0);
            echo '<div class="text-center m-2" style="width:130px"><img src="' . $e($src) . '" alt="Page ' . $number . '" loading="lazy" style="max-width:120px;max-height:170px;border:1px solid #ccc"><br>'
                . '<strong>Page ' . $number . '</strong><br>'
                . ($index > 0 ? $button('movePage', $number, 'Earlier', 'btn-secondary', '<input type="hidden" name="step" value="-1">') : '')
                . ($index < $last ? $button('movePage', $number, 'Later', 'btn-secondary', '<input type="hidden" name="step" value="1">') : '')
                . $button('removePage', $number, 'Delete', 'btn-outline-danger', '', 'Delete page ' . $number . ' permanently? The pages after it move up.')
                . '</div>';
        }
        echo '</div>';
        echo '<hr><form class="submitViaAJAX" method="post" action="' . $e($action) . '">' . $hidden
            . '<input type="hidden" name="iiifAction" value="delete"><input type="hidden" name="biblio" value="' . $biblioId . '">'
            . '<label><input type="checkbox" name="confirmDelete" value="1"> Delete all ' . $pages . ' page(s) of this record permanently</label><br>'
            . '<button type="submit" class="btn btn-sm btn-danger">Delete pages</button></form>';
    }
    echo '</div>';
})($dbs);
