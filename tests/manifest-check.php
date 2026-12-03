<?php
// Plain-PHP checks of the plugin's manifest. No Joomla needed:
//   php tests/manifest-check.php
// Exits 1 when an expectation fails.
//
// Joomla learns of a release from the update server the manifest names: the website's update manifest for this
// plugin, built from the website's _data/integrations/virtuemart.yml, which a release raises with the version. An update
// server nobody answers at leaves every shop on the version it installed. The README names the version in its table and
// at the head of its version history.

// A check for the command line, and nothing a web server should answer with. (The plugin's zip leaves tests/ out.)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

const UPDATE_SERVER = 'https://www.paymenthood.com/updates/joomla/plg_vmpayment_paymenthood.xml';

$root     = dirname(__DIR__);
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

$manifest = simplexml_load_file("$root/paymenthood.xml");
check('the manifest parses', $manifest !== false);

$version = (string) ($manifest->version ?? '');
check("the manifest names a version ($version)", preg_match('/^\d+\.\d+\.\d+$/', $version) === 1);

// The store's sandbox or live mode is the plugin's one setting (its global params): a payment method carries none of its own.
$methodFields = $manifest->xpath('/extension/vmconfig//field[@name="sandbox"]');
check('the payment method\'s settings carry no sandbox choice of their own', $methodFields === array());

// An update adds the plugin table's new columns itself: VirtueMart adds them only when a payment method is saved.
check('the manifest names its install and update script, which is there', trim((string) ($manifest->scriptfile ?? '')) === 'script.php'
    && is_file("$root/script.php"));

$servers = $manifest->updateservers->server ?? array();
check('the manifest names one update server, the website\'s for this plugin', count($servers) === 1
    && (string) $servers[0]['type'] === 'extension' && trim((string) $servers[0]) === UPDATE_SERVER);

$readme = (string) file_get_contents("$root/README.md");

if (preg_match('/^\| Version \| (\S+) \|/m', $readme, $match) === 1) {
    check("README.md's table names the manifest's version ($version)", $match[1] === $version);
}

// A release says what it changed: the version history's newest entry is the manifest's version.
$history = strstr($readme, "\n## Version history\n");
check("README.md's version history starts with the manifest's version ($version)", $history !== false
    && preg_match('/\n### (\S+)/', $history, $entry) === 1 && $entry[1] === $version);

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";

exit($failures === 0 ? 0 : 1);
