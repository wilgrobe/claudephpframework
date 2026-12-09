<?php
declare(strict_types=1);

namespace Tests\Unit\Views;

use PHPUnit\Framework\TestCase;

/**
 * No view prints its own comments into the page.
 *
 * Inside a // comment the PHP close tag still ENDS PHP mode, so a usage example such as
 * "//   <?php include '_x.php'; ?>" sends every following comment line to the browser as page text — and any
 * example <input> in those lines becomes a real form field. Found 9 Dec 2026 on /admin/menus/{id}/items
 * (_modal_field_kit.php) and in three Builder partials; _password_toggle.php had the same bug before.
 *
 * Detected from the tokens: a // comment, then the close tag, then page text that itself starts with //.
 * A comment's last line ending in the close tag on purpose ("// … ?>" then markup) does not match.
 */
final class NoCommentLeakTest extends TestCase
{
    /** @return list<string> */
    private static function viewFiles(): array
    {
        $root = dirname(__DIR__, 3);
        $files = [];
        foreach ([$root . '/app/Views', $root . '/modules'] as $dir) {
            if (!is_dir($dir)) continue;
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $p = str_replace('\\', '/', $f->getPathname());
                if (str_ends_with($p, '.php') && preg_match('#/Views/#', $p)) $files[] = $p;
            }
        }
        return $files;
    }

    /** @return list<string> "line: text" for each leak in $source */
    public static function leaks(string $source): array
    {
        $t = @token_get_all($source);
        $out = [];
        for ($i = 2, $n = count($t); $i < $n; $i++) {
            if (is_array($t[$i]) && $t[$i][0] === T_INLINE_HTML && preg_match('#^\s*//#', $t[$i][1])
                && is_array($t[$i - 1]) && $t[$i - 1][0] === T_CLOSE_TAG
                && is_array($t[$i - 2]) && $t[$i - 2][0] === T_COMMENT && str_starts_with($t[$i - 2][1], '//')) {
                $out[] = $t[$i][2] . ': ' . trim((string) strtok($t[$i][1], "\n"));
            }
        }
        return $out;
    }

    public function test_the_detector_finds_the_bug_and_spares_the_idiom(): void
    {
        $bug = "<?php\n// Usage:\n//   <?php include 'x.php'; ?>\n//   ...your view...\n// more\n?>\n<p>hi</p>\n";
        $this->assertCount(1, self::leaks($bug));
        $idiom = "<p>a</p>\n<?php // a note that ends\n      // here on purpose. ?>\n<div>b</div>\n";
        $this->assertSame([], self::leaks($idiom));
        $this->assertSame([], self::leaks("<?php\n/* <?php include 'x.php'; ?> */\n// fine\n"), 'a close tag in /* */ does not end PHP');
    }

    public function test_no_view_prints_its_comments(): void
    {
        $files = self::viewFiles();
        $this->assertNotEmpty($files);
        $found = [];
        foreach ($files as $f) {
            foreach (self::leaks((string) file_get_contents($f)) as $l) $found[] = basename(dirname($f)) . '/' . basename($f) . ':' . $l;
        }
        $this->assertSame([], $found, "comment text printed into the page:\n" . implode("\n", $found));
    }
}
