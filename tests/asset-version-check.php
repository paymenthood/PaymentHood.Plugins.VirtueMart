<?php
// Plain-PHP checks that every stylesheet, script and image the plugin serves carries its version. No Joomla needed:
//   php tests/asset-version-check.php
// Exits 1 when an expectation fails.
//
// A shop's caches (a CDN, a proxy, a tunnel) and its visitors' browsers keep a file for as long as its address stays
// the same. The version in the address (?v=, the file's time, which an install or an update writes anew) is what makes
// them take the new file with the update that brings it. So every address of one of the plugin's files is made by
// AssetVersion::url(), and none is written by hand.

namespace Joomla\CMS\Uri {

    // Joomla's Uri, for a site installed under /shop
    class Uri
    {
        public static function root($pathonly = false, $path = null)
        {
            return $pathonly ? '/shop' : 'https://example.com/shop/';
        }
    }
}

namespace {

    use PaymentHood\Plugin\Payment\Paymenthood\Helper\AssetVersion;

    // A check for the command line, and nothing a web server should answer with. (The plugin's zip leaves tests/ out.)
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);

        exit;
    }

    define('_JEXEC', 1);
    define('JPATH_ROOT', sys_get_temp_dir() . '/paymenthood-asset-version-' . getmypid());

    require __DIR__ . '/../src/Helper/AssetVersion.php';

    $failures = 0;

    function check(string $name, bool $condition): void
    {
        global $failures;

        if (!$condition) {
            $failures++;
            echo "FAIL  $name\n";

            return;
        }

        echo "ok    $name\n";
    }

    function section(string $title): void
    {
        echo "\n$title\n";
    }

    section('AssetVersion::url()');

    $path = 'media/plg_vmpayment_paymenthood/css/setupbutton.css';
    $file = JPATH_ROOT . '/' . $path;
    mkdir(dirname($file), 0777, true);
    file_put_contents($file, '/* a stylesheet */');
    touch($file, 1790000000);
    clearstatcache();

    check('a file of the plugin\'s gets its address from the site\'s root, with its time as the version',
        AssetVersion::url($path) === "/shop/$path?v=1790000000");

    touch($file, 1790000100);
    clearstatcache();
    check('an update, which writes the file anew, gives it a new version', AssetVersion::url($path) === "/shop/$path?v=1790000100");
    check('a file that is not there gets its address alone', AssetVersion::url('media/none.css') === '/shop/media/none.css');

    unlink($file);
    for ($dir = dirname($file); strlen($dir) >= strlen(JPATH_ROOT); $dir = dirname($dir)) {
        rmdir($dir);
    }

    section('No address of the plugin\'s files is written by hand');

    $root  = dirname(__DIR__);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $count = 0;

    foreach ($files as $entry) {
        $at = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));

        if ($entry->getExtension() !== 'php' || preg_match('#^(tests|vendor|node_modules)/#', $at)
            || $at === 'src/Helper/AssetVersion.php') {
            continue;
        }

        $source = file_get_contents($entry->getPathname());
        $count++;

        // an address made of the site's root and a file's path, or a variable and a file's name, has no version
        check("$at makes no address of a stylesheet, a script or an image without AssetVersion::url()",
            preg_match("/(?:Uri::root\\([^)]*\\)|\\\$\\w+)\\s*\\.\\s*(?:['\"][^'\"]*\\.(?:css|js|png|webp|svg|jpe?g|gif)['\"]|self::\\w*PATH)/i", $source) !== 1);
        check("$at writes no version into an address by hand", preg_match('/[?&]v(?:er)?=/', $source) !== 1);
        // a stylesheet or a script reaches Joomla by the address AssetVersion::url() makes, and by no other
        check("$at gives Joomla no stylesheet or script but by AssetVersion::url()",
            preg_match('/\b(?:addStyleSheet|addScript)\(\s*+(?!AssetVersion::url\()/', $source) !== 1
            && preg_match("/\\bregisterAndUse(?:Style|Script)\\(\\s*['\"][^'\"]*['\"]\\s*,\\s*+(?!AssetVersion::url\\()/", $source) !== 1);
    }

    check('the plugin\'s PHP files are found', $count > 3);

    echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";

    exit($failures === 0 ? 0 : 1);
}
