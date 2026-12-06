<?php
/**
 * Plain PHP tests of the parts that don't need WordPress: php tests/run.php (or make test).
 * WordPress functions they call are stubbed below; Metrika answers come from
 * tests/fixtures (shaped as a real response) or inline JSON.
 */

namespace {
    define('ABSPATH', __DIR__);
    define('MINUTE_IN_SECONDS', 60);
    define('HOUR_IN_SECONDS', 3600);
    define('DAY_IN_SECONDS', 86400);

    function __($text) { return $text; }
    function untrailingslashit($s) { return rtrim($s, '/\\'); }
    function is_wp_error($x) { return $x instanceof WP_Error; }
    class WP_Error {
        public function __construct(private string $message) {}
        public function get_error_message() { return $this->message; }
    }

    // Stubbed HTTP: queued [code, body] answers; requests are recorded
    $GLOBALS['http'] = array();
    $GLOBALS['requests'] = array();
    function wp_remote_get($url, $args) {
        $GLOBALS['requests'][] = array('url' => $url, 'args' => $args);
        return array_shift($GLOBALS['http']);
    }
    // Options in memory; 'home' is the stored address, WP_HOME may differ (_config_wp_home)
    $GLOBALS['options'] = array();
    $GLOBALS['wp_home_constant'] = null;
    function get_option($name, $default = false) {
        $value = $GLOBALS['options'][$name] ?? $default;
        if ('home' === $name && $GLOBALS['wp_home_constant'] && !empty($GLOBALS['home_filter'])) return $GLOBALS['wp_home_constant'];
        return $value;
    }
    function update_option($name, $value) { $GLOBALS['options'][$name] = $value; return true; }
    function delete_option($name) { unset($GLOBALS['options'][$name]); return true; }
    $GLOBALS['home_filter'] = true;
    function has_filter($hook, $cb = false) { return 'option_home' === $hook && $GLOBALS['wp_home_constant'] && $GLOBALS['home_filter'] ? 0 : false; }
    function remove_filter($hook) { if ('option_home' === $hook) $GLOBALS['home_filter'] = false; return true; }
    function add_filter($hook) { if ('option_home' === $hook) $GLOBALS['home_filter'] = true; return true; }
    function home_url() { return $GLOBALS['wp_home_constant'] ?: get_option('home'); }
    function wp_salt($scheme) { return $GLOBALS['salt'] . $scheme; }
    function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
    function wp_date($format) { return '2026-12-06'; }
    $GLOBALS['salt'] = 'salt-a';
    function wp_remote_retrieve_response_code($r) { return $r[0]; }
    function wp_remote_retrieve_body($r) { return $r[1]; }

    $root = dirname(__DIR__);
    foreach (array('settings', 'crypto', 'api', 'auth', 'mapper', 'sync', 'column') as $name) {
        require "$root/includes/class-$name.php";
    }

    $failed = 0;
    $count = 0;
    function check($name, $ok, $detail = '') {
        global $failed, $count;
        $count++;
        if (!$ok) {
            $failed++;
            fwrite(STDERR, "FAIL $name\n" . ('' === $detail ? '' : "  $detail\n"));
        }
    }
    function fixture($name) { return file_get_contents(__DIR__ . "/fixtures/$name"); }
    function query_of($i) {
        parse_str(parse_url($GLOBALS['requests'][$i]['url'], PHP_URL_QUERY), $q);
        return $q;
    }
}

namespace ViewsForMetrika {
    $params = array('ids' => 123, 'metrics' => 'ym:pv:pageviews', 'dimensions' => 'ym:pv:URLPath', 'filters' => "ym:pv:URLDomain=='example.org'", 'date1' => '2019-02-01', 'date2' => 'today', 'accuracy' => 'full');

    // --- Api::table: pagination ---------------------------------------------
    $GLOBALS['http'] = array(array(200, fixture('metrika-page-1.json')), array(200, fixture('metrika-page-2.json')));
    $GLOBALS['requests'] = array();
    $result = Api::table('TOKEN', $params, 4);
    check('table reads all pages', isset($result['rows']) && 7 === count($result['rows']), json_encode($result));
    check('table sends the OAuth header', 'OAuth TOKEN' === $GLOBALS['requests'][0]['args']['headers']['Authorization']);
    $q = query_of(1);
    check('table asks for the next offset', '5' === $q['offset'] && '4' === $q['limit']);
    check('table passes the report parameters', "ym:pv:URLDomain=='example.org'" === $q['filters'] && 'full' === $q['accuracy'] && '123' === $q['ids']);
    check('table reports unsampled data', false === $result['sampled']);

    // --- Api::table: errors keep the HTTP status ------------------------------
    $GLOBALS['http'] = array(array(403, '{"errors":[{"error_type":"access_denied"}],"code":403,"message":"Access is denied"}'));
    $result = Api::table('TOKEN', $params);
    check('a 403 comes back with its message', 403 === ($result['code'] ?? null) && str_contains($result['error'], 'Access is denied'));
    $GLOBALS['http'] = array(new \WP_Error('cURL error 28: timeout'));
    $result = Api::table('TOKEN', $params);
    check('a network error is code 0', 0 === ($result['code'] ?? null));
    $GLOBALS['http'] = array(array(200, fixture('metrika-page-1.json')), array(502, '<html>Bad Gateway</html>'));
    $result = Api::table('TOKEN', $params, 4);
    check('a failed second page fails the whole table', !isset($result['rows']) && 502 === $result['code']);
    $GLOBALS['http'] = array(array(200, '{"data": "nope"}'));
    $result = Api::table('TOKEN', $params);
    check('a 200 without data is an error', -1 === ($result['code'] ?? null));

    // --- Api::table_or_sampled: "too complicated" → accuracy high -------------
    $phrases = array('ids' => 123, 'metrics' => 'ym:s:visits', 'dimensions' => 'ym:s:searchPhrase', 'date1' => '2019-02-01', 'date2' => 'today');
    $GLOBALS['http'] = array(
        array(400, '{"errors":[{"error_type":"query_error"}],"code":400,"message":"Query is too complicated. Please reduce the date interval or sampling."}'),
        array(200, '{"sampled":false,"total_rows":2,"data":[{"dimensions":[{"name":"neural networks"}],"metrics":[12]},{"dimensions":[{"name":"corpus"}],"metrics":[3]}]}'),
    );
    $GLOBALS['requests'] = array();
    $result = Api::table_or_sampled('TOKEN', $phrases, 50, 50);
    check('a too complicated report is asked again', 2 === count($GLOBALS['requests']) && 'full' === query_of(0)['accuracy'] && 'high' === query_of(1)['accuracy']);
    check('the second answer is used', array('neural networks' => 12, 'corpus' => 3) === ($result['rows'] ?? null));
    $GLOBALS['http'] = array(array(400, '{"code":400,"message":"Wrong parameter: filters"}'));
    $GLOBALS['requests'] = array();
    $result = Api::table_or_sampled('TOKEN', $phrases, 50, 50);
    check('other 400s are not retried', 1 === count($GLOBALS['requests']) && 400 === $result['code']);

    check('quote escapes quotes and backslashes', "'it\\'s \\\\'" === Api::quote("it's \\"));

    // --- Mapper ---------------------------------------------------------------
    $GLOBALS['http'] = array(array(200, fixture('metrika-page-1.json')), array(200, fixture('metrika-page-2.json')));
    $rows = Api::table('TOKEN', $params, 4)['rows'];
    $slug = 'byl-li-genocid-statistika-gibeli-zhitelej-donbassa-v-2014-2021-godah';
    $paths = array("/infographics/$slug/" => 10, '/about/' => 20);
    $agg = Mapper::aggregate($rows, $paths, array($slug => 10));
    check('current path, path without a slash and an old category (slug) are summed', 312120 + 44470 + 120 === ($agg['views'][10] ?? null), json_encode($agg));
    check('upper case maps', 10 === ($agg['views'][20] ?? null), json_encode($agg));
    check('home, archives and an old path stay unmapped', 276585 + 3461 + 5 === $agg['unmapped']);
    check('total is every row', 636771 === $agg['total'] && array_sum($agg['views']) + $agg['unmapped'] === $agg['total']);

    // A site-specific rule through the filter, e.g. a recorded old address
    $agg = Mapper::aggregate($rows, $paths, array($slug => 10), fn($path) => '/old-about/' === $path ? 20 : 0);
    check('the fallback maps what the rules did not', 15 === ($agg['views'][20] ?? null) && 276585 + 3461 === $agg['unmapped'], json_encode($agg));
    $agg = Mapper::aggregate($rows, $paths, array());
    check('without the slug the old category stays unmapped', 312120 + 120 === $agg['views'][10]);

    check('normalize drops the query and decodes', '/news/а/' === Mapper::normalize('/News/%D0%B0?utm=1'));
    check('normalize keeps the root', '/' === Mapper::normalize('/') && '/' === Mapper::normalize(''));
    check('last segment', 'b' === Mapper::last_segment('/a/b/') && 'a' === Mapper::last_segment('/a/') && '' === Mapper::last_segment('/'));

    // --- Sync::check_total ----------------------------------------------------
    check('an empty answer is an error', isset(Sync::check_total(array('rows' => array()), 0)['error']));
    check('under half of the last total is an error', isset(Sync::check_total(array('rows' => array('/' => 49)), 100)['error']));
    check('half or more is fine', !isset(Sync::check_total(array('rows' => array('/' => 50)), 100)['error']));
    check('the first run has no baseline', !isset(Sync::check_total(array('rows' => array('/' => 1)), 0)['error']));

    // --- Crypto ---------------------------------------------------------------
    $key = Crypto::key('example.org', 'salt-1');
    $blob = Crypto::encrypt('y0_secret', $key);
    check('encrypt round-trips', 'y0_secret' === Crypto::decrypt($blob, $key));
    check('the blob does not contain the token', !str_contains($blob, 'secret') && !str_contains(base64_decode($blob), 'y0_secret'));
    check('another site cannot decrypt', null === Crypto::decrypt($blob, Crypto::key('dev.example.org', 'salt-1')));
    check('other salts cannot decrypt', null === Crypto::decrypt($blob, Crypto::key('example.org', 'salt-2')));
    check('a damaged blob is null', null === Crypto::decrypt(substr($blob, 0, -4) . 'AAAA', $key) && null === Crypto::decrypt('!!', $key));

    // --- Auth -----------------------------------------------------------------
    // RFC 7636, appendix B
    check('PKCE S256 challenge', 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM' === Auth::challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'));
    $verifier = Auth::new_verifier();
    check('a verifier is 43-128 unreserved characters', (bool) preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier));
    parse_str(parse_url(Auth::authorize_url('0123456789abcdef0123456789abcdef', $verifier), PHP_URL_QUERY), $q);
    check('authorize URL asks for a code with S256 and Yandex\'s code page',
        'code' === $q['response_type'] && 'S256' === $q['code_challenge_method'] && Auth::challenge($verifier) === $q['code_challenge']
        && 'https://oauth.yandex.ru/verification_code' === $q['redirect_uri'] && !isset($q['client_secret']));
    check('the binding ignores the scheme and a trailing slash', 'example.org/blog' === Auth::site_of('https://Example.org/blog/') && Auth::site_of('http://example.org') === Auth::site_of('https://example.org'));

    // --- Auth: the binding (a copy never gets the token) ------------------------
    $GLOBALS['options']['home'] = 'https://example.org';
    Auth::save('y0_real', 3600, 'code');
    check('connected on its own site', 'connected' === Auth::state() && 'y0_real' === Auth::token());
    check('the stored record holds no plain token', !str_contains(serialize(get_option(Auth::OPTION)), 'y0_real'));

    $GLOBALS['wp_home_constant'] = 'http://internal-proxy:8080';
    check('a WP_HOME from the request host does not change the binding', 'example.org' === Auth::site() && 'y0_real' === Auth::token());
    check('the filter on home is put back', true === $GLOBALS['home_filter']);
    $GLOBALS['wp_home_constant'] = null;

    $GLOBALS['options']['home'] = 'https://dev.example.org';
    check('a copy at another address gets no token', 'other_site' === Auth::state() && null === Auth::token());
    $GLOBALS['options']['home'] = 'https://example.org';

    $GLOBALS['salt'] = 'salt-b';
    check('other salts: unreadable, no token', 'unreadable' === Auth::state() && null === Auth::token());
    $GLOBALS['salt'] = 'salt-a';

    $record = get_option(Auth::OPTION);
    $record['expires'] = time() - 1;
    update_option(Auth::OPTION, $record);
    check('an expired token is reported as expired', 'expired' === Auth::state());
    delete_option(Auth::OPTION);
    check('nothing stored: none', 'none' === Auth::state() && null === Auth::token());

    // --- The «Metrika» link: the format Metrika's UI accepts ---------------------
    $GLOBALS['options']['home'] = 'https://example.org';
    $GLOBALS['options'][Settings::OPTION] = array('counter' => 123, 'counter_created' => '2019-02-01');
    parse_str(parse_url(Column::report_url('/news/a/'), PHP_URL_QUERY), $q);
    check('the Metrika link filters by the full URL over the last month',
        "(ym:pv:URL=='https://example.org/news/a/')" === $q['filter'] && 'month' === $q['period'] && !isset($q['date1']) && '123' === $q['id'], json_encode($q));
    unset($GLOBALS['options'][Settings::OPTION]);

    // --- Settings -------------------------------------------------------------
    check('host: scheme, port and path are dropped', 'sysblok.ru' === Settings::sanitize_host(' https://SysBlok.ru:443/x?y '));
    check('host: junk is refused', '' === Settings::sanitize_host("a'b"));
    check('date: valid only', '2019-02-01' === Settings::sanitize_date('2019-02-01') && '' === Settings::sanitize_date('2019-02-30') && '' === Settings::sanitize_date('01.02.2019'));
    check('client ID: 32 hex', '0123456789abcdef0123456789abcdef' === Settings::sanitize_client_id('0123456789ABCDEF0123456789abcdef') && '' === Settings::sanitize_client_id('x'));

    echo "$count checks, $failed failed\n";
    exit($failed ? 1 : 0);
}
