<?php
// Plain-PHP checks that the plugin's admin cards are dark exactly where the Joomla admin is. No Joomla needed:
//   php tests/admin-theme-check.php
// Exits 1 when an expectation fails.
//
// Joomla 5.1 and later put data-bs-theme="dark" on <html> for a dark admin; Joomla 5.0's admin is dark wherever the
// system is and says nothing, so AdminTheme's script puts data-ph-dark there; Joomla 4 has no dark admin. A card that
// followed the system's dark mode itself turned dark in a light admin (Joomla 4, a Joomla 5.1 set to light), and one
// that only read data-bs-theme showed its light artwork on Joomla 5.0's dark admin.

// A check for the command line, and nothing a web server should answer with. (The plugin's zip leaves tests/ out.)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

define('_JEXEC', 1);
define('JVERSION', '5.0.3');

require __DIR__ . '/../src/Helper/AdminTheme.php';

use PaymentHood\Plugin\Payment\Paymenthood\Helper\AdminTheme;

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

section('AdminTheme::followsSystem()');

foreach (['5.0.0' => true, '5.0.3' => true, '4.4.9' => false, '5.1.0' => false, '5.2.6' => false, '6.0.0' => false] as $version => $expected) {
    check("Joomla $version " . ($expected ? 'gets' : 'does not get') . ' the script', AdminTheme::followsSystem($version) === $expected);
}

check('the script puts data-ph-dark on <html> while the system is dark, and follows its changes',
    str_contains(AdminTheme::SCRIPT, "toggleAttribute('data-ph-dark'") && str_contains(AdminTheme::SCRIPT, "addEventListener('change'"));

section('The admin cards read the admin\'s theme, never the system\'s');

$root  = dirname(__DIR__);
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$count = 0;

foreach ($files as $entry) {
    $at = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));

    if (!in_array($entry->getExtension(), ['php', 'css', 'js'], true) || preg_match('#^(tests|vendor|node_modules)/#', $at)
        || $at === 'src/Helper/AdminTheme.php') {
        continue;
    }

    $source = file_get_contents($entry->getPathname());
    $count++;

    check("$at names no class Joomla never sets (joomla-color-scheme-dark)", !str_contains($source, 'joomla-color-scheme-dark'));

    // The shop's checkout has no admin theme: its loading overlay follows the visitor's system.
    $systemRules = array_filter(preg_split('/\R/', $source), static fn ($line) => str_contains($line, 'prefers-color-scheme')
        && !str_contains($line, 'ph-loading-overlay'));
    check("$at follows no system dark mode in the admin", $systemRules === []);

    preg_match_all('/\[data-bs-theme="dark"\]\s+([^,{\']+)/', $source, $dark);
    foreach (array_unique(array_map('trim', $dark[1])) as $selector) {
        check("$at: $selector is dark on Joomla 5.0 too ([data-ph-dark])",
            preg_match('/\[data-ph-dark\]\s+' . preg_quote($selector, '/') . '\s*[,{\']/', $source) === 1);
    }

    // a file that loads the admin stylesheets, or draws the order card, puts the script on Joomla 5.0's page
    if (preg_match('#^(src|layouts)/#', $at) && preg_match('/setupbutton\.css|providers\.css|ph-od-card/', $source) === 1
        && preg_match('/\b(addStyleSheet|registerAndUseStyle|addStyleDeclaration)\(/', $source) === 1) {
        check("$at registers AdminTheme where it loads the admin's styles", str_contains($source, 'AdminTheme::register()'));
    }
}

check('the plugin\'s files are found', $count > 3);

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";

exit($failures === 0 ? 0 : 1);
