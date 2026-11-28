<?php
/**
 * Role Synchronizer: interface languages over HTTP, on the throw-away copy
 * prepared with seed.php.
 *
 *   php tests/locale-test.php en_US tr_TR it_IT
 *
 * For each language (it must be an interface language of journal B): the
 * settings window, the plugin list and an error answer must show no raw key
 * (##...##). A language the plugin has no file for must show the plugin's
 * texts in English and OJS's own texts (the role names) in that language.
 * Switch the "Default Translation" plugin off first: it hides missing keys.
 */

if (PHP_SAPI !== 'cli') exit(1);
$local = json_decode((string) @file_get_contents(__DIR__ . '/local.json'), true);
if (!$local) {
    fwrite(STDERR, "tests/local.json is missing: run seed.php first.\n");
    exit(1);
}
$locales = array_slice($argv, 1) ?: array('en_US', 'tr_TR', 'it_IT');
$failed = 0;
$jar = tempnam(sys_get_temp_dir(), 'rs');

function request($url, $post = null) {
    global $jar;
    $curl = curl_init($url);
    curl_setopt_array($curl, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 120));
    if ($post !== null) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = curl_exec($curl);
    curl_close($curl);
    return (string) $body;
}

function check($name, $ok, $detail = '') {
    global $failed;
    if (!$ok) $failed++;
    echo ($ok ? 'ok    ' : 'FAIL  ') . $name . ($detail !== '' ? '  [' . $detail . ']' : '') . "\n";
}

function po($locale) {
    $file = dirname(__DIR__) . "/locale/$locale/locale.po";
    $texts = array();
    if (is_file($file) && preg_match_all('/^msgid "(plugins[^"]+)"\s*\nmsgstr "((?:[^"\\\\]|\\\\.)*)"/m', str_replace("\r\n", "\n", file_get_contents($file)), $matches)) {
        $texts = array_combine($matches[1], array_map('stripcslashes', $matches[2]));
    }
    return $texts;
}

$base = $local['baseUrl'] . '/index.php/' . $local['b']['path'];
preg_match('/name="csrfToken" value="([^"]+)"/', request("$base/login"), $matches);
request("$base/login/signIn", array('username' => 'rs_admin', 'password' => $local['password'], 'csrfToken' => $matches[1]));

$english = po('en_US');
$prefix = 'plugins.generic.roleSynchronizer.';
$reviewerEnglish = null;

foreach ($locales as $locale) {
    echo "== $locale ==\n";
    request("$base/user/setLocale/$locale");
    $own = po($locale);
    $expected = $own + $english; // the language's own text first, English for the rest

    $json = json_decode(request("$base/\$\$\$call\$\$\$/grid/settings/plugins/settings-plugin-grid/manage?verb=settings&plugin=rolesynchronizerplugin&category=generic"), true);
    $html = is_array($json) && !empty($json['status']) ? (string) $json['content'] : '';
    check('the settings window opens', $html !== '' && strpos($html, 'roleSynchronizerSettings') !== false);
    check('no raw key in the settings window', substr_count($html, '##') === 0, substr_count($html, '##') . ' x ##');
    $text = html_entity_decode($html, ENT_QUOTES, 'UTF-8');
    $config = preg_match('/data-config="([^"]*)"/', $html, $matches) ? json_decode(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'), true) : null;
    check('the script texts are complete', is_array($config) && count($config['texts']) > 40 && !preg_grep('/^##/', $config['texts']));

    $wrong = 0;
    foreach (array('tab.copy', 'tab.history', 'settings.description', 'settings.selectSource', 'settings.advanced', 'preview.confirm', 'history.description') as $key) {
        if (strpos($text, $expected[$prefix . $key]) === false) $wrong++;
    }
    check($own ? 'the window is in ' . $locale : 'the window falls back to English', $wrong === 0, "$wrong text(s) differ");
    if (is_array($config)) {
        check('script texts: ' . ($own ? $locale : 'English'), $config['texts']['undoStart'] === $expected[$prefix . 'js.undoStart'] && $config['texts']['previewSummary'] === $expected[$prefix . 'js.previewSummary']);
    }

    // OJS's own text: the reviewer role name, as OJS translates it
    $reviewer = preg_match('/class="rs_role" value="' . (int) $local['roles']['reviewer'] . '">\s*([^<]+)</', $html, $matches) ? trim(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8')) : '';
    if ($locale === 'en_US') $reviewerEnglish = $reviewer;
    check('role names come from OJS', $reviewer !== '' && strpos($reviewer, '##') === false && ($locale === 'en_US' || $reviewerEnglish === null || $reviewer !== $reviewerEnglish), $reviewer);

    $grid = json_decode(request("$base/\$\$\$call\$\$\$/grid/settings/plugins/settings-plugin-grid/fetch-grid"), true);
    $gridHtml = is_array($grid) ? html_entity_decode((string) $grid['content'], ENT_QUOTES, 'UTF-8') : '';
    check('plugin list: name and description', strpos($gridHtml, $expected[$prefix . 'displayName']) !== false && strpos($gridHtml, $expected[$prefix . 'description']) !== false && strpos($gridHtml, '##' . $prefix) === false);

    $answer = json_decode(request("$base/roleSynchronizer/history", array('csrfToken' => 'wrong')), true);
    check('error answer', is_array($answer) && $answer['content'] === $expected[$prefix . 'error.csrf'], is_array($answer) ? (string) $answer['content'] : 'no JSON');
}
request("$base/user/setLocale/en_US");

echo $failed ? "\n$failed FAILED\n" : "\nall passed\n";
exit($failed ? 1 : 0);
