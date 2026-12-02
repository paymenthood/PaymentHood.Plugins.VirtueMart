<?php
// Plain-PHP checks of the plugin's manifest. No Joomla needed:
//   php tests/manifest-check.php
// Exits 1 when an expectation fails.
//
// Joomla learns of a release from the update server the manifest names: the website's update manifest for this
// plugin, built from the website's _data/integrations/virtuemart.yml, which a release raises with the version. An update
// server nobody answers at leaves every shop on the version it installed.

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

$servers = $manifest->updateservers->server ?? array();
check('the manifest names one update server, the website\'s for this plugin', count($servers) === 1
    && (string) $servers[0]['type'] === 'extension' && trim((string) $servers[0]) === UPDATE_SERVER);

if (preg_match('/^\| Version \| (\S+) \|/m', file_get_contents("$root/README.md"), $match) === 1) {
    check("README.md's table names the manifest's version ($version)", $match[1] === $version);
}

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";

exit($failures === 0 ? 0 : 1);
