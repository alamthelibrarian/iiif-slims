<?php
/**
 * Stores IIIF level 0 tiles that were cut in the librarian's browser.
 * No path ever contains client text: every file name is built from checked integers.
 * An upload is collected in a staging folder and published only when it is complete.
 */
class IiifTileStore
{
    const TILE = 512;
    const PREVIEW = 1600;
    const THUMB = 200;
    const MAX_SIDE = 30000;
    const MAX_PAGES = 2000;
    const MAX_BYTES = 2097152;

    private $root;

    /** @param string $root the images/iiif folder, with a trailing separator */
    public function __construct(string $root)
    {
        $this->root = $root;
    }

    /** Scale factors, in the same way libvips chooses them. */
    public static function scaleFactors(int $width, int $height): array
    {
        $factors = [1];
        for ($s = 1; max($width, $height) > self::TILE * $s * 2; $s *= 2) $factors[] = $s * 2;
        return $factors;
    }

    /** @return array<string, array{int,int}> relative path => pixel size of every file a page needs */
    public static function parts(int $width, int $height): array
    {
        self::checkSize($width, $height);
        $parts = [];
        foreach (self::scaleFactors($width, $height) as $s) {
            $step = self::TILE * $s;
            for ($y = 0; $y < $height; $y += $step) {
                for ($x = 0; $x < $width; $x += $step) {
                    $rw = min($step, $width - $x);
                    $rh = min($step, $height - $y);
                    $w = intdiv($rw + $s - 1, $s);
                    $h = intdiv($rh + $s - 1, $s);
                    $parts["$x,$y,$rw,$rh/$w,$h/0/default.jpg"] = [$w, $h];
                }
            }
        }
        $parts['preview.jpg'] = self::fit($width, $height, self::PREVIEW);
        $parts['thumb.jpg'] = self::fit($width, $height, self::THUMB);
        return $parts;
    }

    public static function fit(int $width, int $height, int $limit): array
    {
        $ratio = min(1, $limit / max($width, $height));
        return [max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio))];
    }

    private static function checkSize(int $width, int $height): void
    {
        // An image that fits in one tile is requested differently by viewers, so it is refused.
        if (max($width, $height) <= self::TILE) throw new RuntimeException('The image is too small. The long side must exceed 512 pixels.');
        if (min($width, $height) < 1 || max($width, $height) > self::MAX_SIDE) throw new RuntimeException('Unsupported image size.');
    }

    public function start(): string
    {
        $job = bin2hex(random_bytes(16));
        $this->makeDir($this->root . '.staging');
        // Leftovers of interrupted uploads are removed after a day.
        foreach (glob($this->root . '.staging/*', GLOB_ONLYDIR) ?: [] as $old) {
            if (filemtime($old) < time() - 86400) $this->remove($old);
        }
        $this->makeDir($this->job($job, false));
        $this->writeHtaccess();
        return $job;
    }

    /**
     * Files here change when pages are moved or deleted, and a cache in front of
     * the server (seen on shared hosting) kept serving the old info.json from
     * its own guess at freshness. no-cache makes every cache check back first.
     */
    const HTACCESS = "<IfModule mod_headers.c>\n    Header set Access-Control-Allow-Origin \"*\"\n    <FilesMatch \"\\.(json|jpg)\$\">\n        Header set Cache-Control \"no-cache\"\n    </FilesMatch>\n</IfModule>\n<IfModule mod_expires.c>\n    ExpiresActive Off\n</IfModule>\nOptions -Indexes\n";

    public function writeHtaccess(): void
    {
        $htaccess = $this->root . '.htaccess';
        if (!is_file($htaccess) || file_get_contents($htaccess) !== self::HTACCESS) {
            file_put_contents($htaccess, self::HTACCESS);
        }
    }

    /**
     * A tile is identified by plain integer fields rather than a slash-and-comma
     * path string: some hosting firewalls flag a POST field that looks like a
     * URL path as a traversal attempt, even though nothing here reads a path
     * from the client. $region is [x, y, w, h] or null for preview/thumb.
     */
    public static function fileName(?array $region): string
    {
        if ($region === null) return null; // caller passes 'preview' or 'thumb' literally
        [$x, $y, $w, $h] = $region;
        return "$x,$y,$w,$h";
    }

    public function savePart(string $job, int $page, int $width, int $height, string $kind, array $region, string $bytes): void
    {
        $parts = self::parts($width, $height);
        if ($kind === 'preview' || $kind === 'thumb') {
            $part = $kind . '.jpg';
        } elseif ($kind === 'tile') {
            // Region alone can be ambiguous: the same left-over edge pixels can be
            // requested at two different scale factors, each with its own output
            // size, so the output size is part of the lookup too.
            if (count($region) !== 6) throw new RuntimeException('Unknown file for this page.');
            [$x, $y, $rw, $rh, $outW, $outH] = array_map('intval', $region);
            $name = "$x,$y,$rw,$rh/$outW,$outH/0/default.jpg";
            if (!isset($parts[$name])) throw new RuntimeException('Unknown file for this page.');
            $part = $name;
        } else {
            throw new RuntimeException('Unknown file for this page.');
        }
        if (!isset($parts[$part])) throw new RuntimeException('Unknown file for this page.');
        if (strlen($bytes) > self::MAX_BYTES) throw new RuntimeException('The file is too large.');
        $size = @getimagesizefromstring($bytes);
        if (!$size || $size[2] !== IMAGETYPE_JPEG || [$size[0], $size[1]] !== $parts[$part]) {
            throw new RuntimeException('The file is not the expected JPEG.');
        }
        $target = $this->job($job) . '/' . $this->pageName($page) . '/' . $part;
        $this->makeDir(dirname($target));
        if (file_put_contents($target, $bytes) !== strlen($bytes)) throw new RuntimeException('The file could not be written. Check the disk quota.');
    }

    /** Checks a staged page and writes its info.json. */
    public function finishPage(string $job, int $page, int $width, int $height): void
    {
        $directory = $this->job($job) . '/' . $this->pageName($page);
        foreach (array_keys(self::parts($width, $height)) as $part) {
            if (!is_file($directory . '/' . $part)) throw new RuntimeException('Page ' . $page . ' is incomplete.');
        }
        file_put_contents($directory . '/size.json', json_encode([$width, $height]));
    }

    /** Moves the finished pages after the record's existing pages. @return int number of pages added */
    public function publish(string $job, int $biblioId, string $baseUrl): int
    {
        $source = $this->job($job);
        $target = $this->root . $biblioId;
        $this->makeDir($target);
        $next = 1;
        foreach (glob($target . '/p*', GLOB_ONLYDIR) ?: [] as $existing) {
            if (preg_match('/^p(\d+)$/', basename($existing), $found)) $next = max($next, (int) $found[1] + 1);
        }

        $pages = glob($source . '/p*', GLOB_ONLYDIR) ?: [];
        sort($pages);
        $added = 0;
        foreach ($pages as $page) {
            if (!is_file($page . '/size.json')) continue;
            [$width, $height] = json_decode(file_get_contents($page . '/size.json'), true);
            $name = $this->pageName($next++);
            file_put_contents($page . '/info.json', json_encode([
                '@context' => 'http://iiif.io/api/image/3/context.json',
                'id' => rtrim($baseUrl, '/') . '/images/iiif/' . $biblioId . '/' . $name,
                'type' => 'ImageService3',
                'profile' => 'level0',
                'protocol' => 'http://iiif.io/api/image',
                'tiles' => [['width' => self::TILE, 'scaleFactors' => self::scaleFactors($width, $height)]],
                'width' => $width,
                'height' => $height,
            ], JSON_UNESCAPED_SLASHES));
            unlink($page . '/size.json');
            $destination = $target . '/' . $name;
            // A plain rename() of a whole directory tree was observed to report
            // success while silently dropping some files on this host's
            // filesystem, so each file is copied and size-checked individually,
            // and the staged copy is removed only once every file has verified.
            $this->copyVerified($page, $destination);
            $this->remove($page);
            $added++;
        }
        $this->remove($source);
        return $added;
    }

    /** Copies every file under $from to $to, checking each one landed intact. */
    private function copyVerified(string $from, string $to): void
    {
        $this->makeDir($to);
        foreach (array_diff(scandir($from), ['.', '..']) as $name) {
            $source = $from . '/' . $name;
            $destination = $to . '/' . $name;
            if (is_dir($source)) {
                $this->copyVerified($source, $destination);
                continue;
            }
            $bytes = file_get_contents($source);
            if ($bytes === false || file_put_contents($destination, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('A page could not be published: ' . $name . ' did not copy.');
            }
            clearstatcache(true, $destination);
            if (filesize($destination) !== strlen($bytes)) {
                throw new RuntimeException('A page could not be published: ' . $name . ' arrived incomplete.');
            }
        }
    }

    public function pageCount(int $biblioId): int
    {
        return count(glob($this->root . $biblioId . '/p*', GLOB_ONLYDIR) ?: []);
    }

    public function deletePages(int $biblioId): void
    {
        if ($biblioId < 1) throw new RuntimeException('Invalid record.');
        $this->remove($this->root . $biblioId);
    }

    /** @return int[] the page numbers a record has, in order */
    public function pages(int $biblioId): array
    {
        $numbers = [];
        foreach (glob($this->root . $biblioId . '/p*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (preg_match('/^p(\d+)$/', basename($directory), $found)) $numbers[] = (int) $found[1];
        }
        sort($numbers);
        return $numbers;
    }

    /** Deletes one page; the pages after it move up so the numbering has no gap. */
    public function removePage(int $biblioId, int $page): void
    {
        if ($biblioId < 1) throw new RuntimeException('Invalid record.');
        $order = $this->pages($biblioId);
        $position = array_search($page, $order, true);
        if ($position === false) throw new RuntimeException('That page does not exist.');
        array_splice($order, $position, 1);
        $this->reorder($biblioId, $order);
    }

    /** Swaps a page with its neighbour: $step -1 moves it earlier, +1 later. */
    public function movePage(int $biblioId, int $page, int $step): void
    {
        if ($biblioId < 1 || ($step !== -1 && $step !== 1)) throw new RuntimeException('Invalid request.');
        $order = $this->pages($biblioId);
        $position = array_search($page, $order, true);
        if ($position === false) throw new RuntimeException('That page does not exist.');
        $other = $position + $step;
        if (!isset($order[$other])) throw new RuntimeException('The page cannot move further.');
        [$order[$position], $order[$other]] = [$order[$other], $order[$position]];
        $this->reorder($biblioId, $order);
    }

    /**
     * Renumbers a record's pages to 1..n following $order (old page numbers, in
     * the new sequence). Only pages whose number changes are touched. Nothing is
     * renamed: the new copies are built and verified in staging first, then the
     * old folders are removed and the copies are put in place, for the same
     * reason publish() copies instead of renaming. If putting them in place
     * fails, the verified copies stay in staging.
     */
    private function reorder(int $biblioId, array $order): void
    {
        $target = $this->root . $biblioId;
        $existing = $this->pages($biblioId);
        $moved = [];
        $stays = [];
        foreach ($order as $index => $old) {
            if ($old === $index + 1) $stays[$old] = true; else $moved[$index + 1] = $old;
        }
        $this->makeDir($this->root . '.staging');
        $staging = $this->root . '.staging/reorder-' . bin2hex(random_bytes(8));
        $this->makeDir($staging);
        foreach ($moved as $new => $old) {
            $copy = $staging . '/' . $this->pageName($new);
            $this->copyVerified($target . '/' . $this->pageName($old), $copy);
            $info = json_decode((string) @file_get_contents($copy . '/info.json'), true);
            if (!is_array($info) || !is_string($info['id'] ?? null)) throw new RuntimeException('A page has no readable info.json.');
            $info['id'] = preg_replace('@[^/]+$@', $this->pageName($new), $info['id']);
            $json = json_encode($info, JSON_UNESCAPED_SLASHES);
            if (file_put_contents($copy . '/info.json', $json) !== strlen($json)) throw new RuntimeException('A page could not be renumbered.');
        }
        foreach ($existing as $number) {
            if (!isset($stays[$number])) $this->remove($target . '/' . $this->pageName($number));
        }
        foreach ($moved as $new => $old) {
            $this->copyVerified($staging . '/' . $this->pageName($new), $target . '/' . $this->pageName($new));
        }
        $this->remove($staging);
    }

    private function pageName(int $page): string
    {
        if ($page < 1 || $page > self::MAX_PAGES) throw new RuntimeException('Invalid page number.');
        return sprintf('p%04d', $page);
    }

    private function job(string $job, bool $mustExist = true): string
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $job)) throw new RuntimeException('Invalid upload.');
        $path = $this->root . '.staging/' . $job;
        if ($mustExist && !is_dir($path)) throw new RuntimeException('The upload has expired.');
        return $path;
    }

    private function makeDir(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0755, true) && !is_dir($path)) {
            throw new RuntimeException('A folder could not be created under images/iiif.');
        }
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) { unlink($path); return; }
        if (!is_dir($path)) return;
        foreach (array_diff(scandir($path), ['.', '..']) as $name) $this->remove($path . '/' . $name);
        rmdir($path);
    }
}
