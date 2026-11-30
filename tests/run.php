<?php

/**
 * Self-contained test suite: `composer test` (or `php tests/run.php`).
 *
 * Loads the real plugin and the real firebase/php-jwt with minimal stand-ins for the
 * WordPress functions it uses, then signs real RS256 tokens and checks how they are
 * handled, including attack cases. No WordPress install or network access needed.
 */

namespace {
    define('WPINC', 'wp-includes');
    define('HOUR_IN_SECONDS', 3600);
    define('WEEK_IN_SECONDS', 604800);
    ini_set('error_log', '/dev/null');

    // ---- WordPress stand-ins (state in globals so tests can inspect it) ----
    $GLOBALS['wp'] = [
        'options'    => [],
        'transients' => [],
        'hooks'      => [],
        'fetches'    => 0,
        'remote'     => null,
        'url'        => null,
        'logged_in'  => false,
        'cookie_for' => null,
        'activation' => null,
    ];
    class WP_Error { public function get_error_message() { return 'connection failed'; } }
    class Redirect extends \Exception {}

    function get_option($k, $d = false) { return $GLOBALS['wp']['options'][$k] ?? $d; }
    function update_option($k, $v) { $GLOBALS['wp']['options'][$k] = $v; return true; }
    function get_transient($k) { return $GLOBALS['wp']['transients'][$k] ?? false; }
    function set_transient($k, $v, $t) { $GLOBALS['wp']['transients'][$k] = $v; return true; }
    function delete_transient($k) { unset($GLOBALS['wp']['transients'][$k]); return true; }
    function add_action($h, $cb, $p = 10, $a = 1) { $GLOBALS['wp']['hooks'][$h][] = $cb; }
    function add_filter($h, $cb, $p = 10, $a = 1) { $GLOBALS['wp']['hooks'][$h][] = $cb; }
    function do_action(...$a) {}
    function register_activation_hook($f, $cb) { $GLOBALS['wp']['activation'] = $cb; }
    function plugin_basename($f) { return basename($f); }
    function current_time($f) { return gmdate($f); }
    function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
    function is_email($e) { return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : false; }
    function sanitize_text_field($s) { return trim(preg_replace('/[\r\n\t ]+/', ' ', (string) $s)); }
    function sanitize_url($u) { return $u; }
    function wp_unslash($v) { return is_string($v) ? stripslashes($v) : $v; }
    function esc_html__($s, $d = null) { return $s; }
    function __($s, $d = null) { return $s; }
    function wp_kses_post($s) { return $s; }
    function current_user_can($c) { return true; }
    function is_wp_error($r) { return $r instanceof WP_Error; }
    function wp_safe_remote_get($url, $args = []) { $GLOBALS['wp']['fetches']++; $GLOBALS['wp']['url'] = $url; return $GLOBALS['wp']['remote']; }
    function wp_remote_retrieve_response_code($r) { return $r['code']; }
    function wp_remote_retrieve_body($r) { return $r['body']; }
    function is_user_logged_in() { return $GLOBALS['wp']['logged_in']; }
    function get_user_by($field, $value) { return $value === 'alice@example.com' ? (object) ['ID' => 7, 'user_login' => 'alice'] : false; }
    function wp_set_auth_cookie($id) { $GLOBALS['wp']['cookie_for'] = $id; }
    function wp_set_current_user($id) {}
    function admin_url() { return 'https://site.test/wp-admin/'; }
    function wp_safe_redirect($url) { throw new Redirect($url); }
    function wp_die(...$a) { throw new Redirect('wp_die'); }

    require dirname(__DIR__) . '/vendor/autoload.php';
    require dirname(__DIR__) . '/auto-login-for-cloudflare-access.php';
}

namespace AutoLoginWithCloudflare {
    use Firebase\JWT\JWT;

    $pass = 0;
    $fail = 0;
    function check(string $name, bool $ok): void
    {
        global $pass, $fail;
        $ok ? $pass++ : $fail++;
        if (!$ok) {
            echo "FAIL: $name\n";
        }
    }

    // ---- Fixtures ----
    $wp     = &$GLOBALS['wp'];
    $domain = 'team.cloudflareaccess.com';
    $wp['options'] = [
        'AutoLoginWithCloudflare_auth_domain' => $domain,
        'AutoLoginWithCloudflare_aud'         => 'AUD1',
        'AutoLoginWithCloudflare_debug_mode'  => 1,
    ];
    $newKey = function (): array {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $pem);
        $details = openssl_pkey_get_details($res);
        return [$pem, $details['rsa'], $details['key']];
    };
    [$pem1, $rsa1, $pub1] = $newKey();
    [$pem2, $rsa2]        = $newKey();
    $b64 = fn($s) => JWT::urlsafeB64Encode($s);
    $jwk = fn($rsa, $kid, $extra = []) => $extra + ['kty' => 'RSA', 'kid' => $kid, 'alg' => 'RS256', 'use' => 'sig', 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e'])];
    $serve = function (array $keys) use (&$wp) { $wp['remote'] = ['code' => 200, 'body' => json_encode(['keys' => $keys])]; };
    $resetCache = function () use (&$wp) { $wp['transients'] = []; $wp['fetches'] = 0; };

    $claims = ['iss' => "https://$domain", 'aud' => ['AUD1'], 'email' => 'alice@example.com', 'iat' => time(), 'nbf' => time(), 'exp' => time() + 600, 'type' => 'app'];
    $token  = fn($over = [], $kid = 'k1', $pem = null) => JWT::encode(array_merge($claims, $over), $pem ?? $pem1, 'RS256', $kid);
    // Signs without php-jwt's own encode() checks, to build malformed-but-signed tokens.
    $rawToken = function (array $payload, array $header = ['alg' => 'RS256', 'kid' => 'k1', 'typ' => 'JWT']) use ($b64, $pem1) {
        $msg = $b64(json_encode($header)) . '.' . $b64(json_encode($payload));
        openssl_sign($msg, $sig, $pem1, 'SHA256');
        return $msg . '.' . $b64($sig);
    };
    $unsigned = fn($header, $payload) => $b64(json_encode($header)) . '.' . $b64(json_encode($payload)) . '.';

    // ---- Token validation ----
    // Key set like Cloudflare's, plus keys that must be ignored without breaking parsing.
    $serve([
        ['kty' => 'EC', 'crv' => 'P-521', 'x' => 'a', 'y' => 'b', 'kid' => 'p521', 'alg' => 'ES512'],
        ['kty' => 'OKP', 'crv' => 'Ed448', 'x' => 'a', 'kid' => 'ed448'],
        ['kty' => 'oct', 'k' => $b64(str_repeat('s', 32)), 'kid' => 'oct', 'alg' => 'HS256'],
        $jwk($rsa1, 'k1'),
        $jwk($rsa2, 'k2', ['alg' => 'RS512']),
        'garbage',
    ]);
    $resetCache();
    check('valid token', validate_jwt($token()) === 'alice@example.com');
    check('keys fetched from team domain', $wp['url'] === "https://$domain/cdn-cgi/access/certs");
    check('keys cached', validate_jwt($token()) === 'alice@example.com' && $wp['fetches'] === 1);
    check('aud as string', validate_jwt($token(['aud' => 'AUD1'])) === 'alice@example.com');
    $wp['options']['AutoLoginWithCloudflare_aud'] = ' AUD1 ';
    check('aud setting with stray spaces', validate_jwt($token()) === 'alice@example.com');
    $wp['options']['AutoLoginWithCloudflare_aud'] = 'AUD1';

    $noExp = $claims;
    unset($noExp['exp']);
    check('missing exp rejected', validate_jwt($rawToken($noExp)) === null);
    check('expired rejected', validate_jwt($token(['exp' => time() - 10])) === null);
    check('within leeway accepted', validate_jwt($token(['exp' => time() - 2])) === 'alice@example.com');
    check('future nbf rejected', validate_jwt($token(['nbf' => time() + 60])) === null);
    check('non-numeric exp rejected', validate_jwt($rawToken(array_merge($claims, ['exp' => 'never']))) === null);
    check('wrong aud rejected', validate_jwt($token(['aud' => ['OTHER']])) === null);
    check('wrong iss rejected', validate_jwt($token(['iss' => 'https://evil.cloudflareaccess.com'])) === null);
    check('iss suffix trick rejected', validate_jwt($token(['iss' => "https://$domain.evil"])) === null);
    check('missing email rejected', validate_jwt($token(['email' => null])) === null);
    check('array email rejected', validate_jwt($token(['email' => ['alice@example.com']])) === null);
    check('other key, same kid rejected', validate_jwt($token([], 'k1', $pem2)) === null);
    check('RS512 key ignored', validate_jwt(JWT::encode($claims, $pem2, 'RS512', 'k2')) === null);
    check('alg none rejected', validate_jwt($unsigned(['alg' => 'none', 'kid' => 'k1'], $claims)) === null);
    check('HS256 with public key rejected', validate_jwt(JWT::encode($claims, $pub1, 'HS256', 'k1')) === null);
    check('HS256 via oct key rejected', validate_jwt(JWT::encode($claims, str_repeat('s', 32), 'HS256', 'oct')) === null);
    check('PS256 rejected', validate_jwt($unsigned(['alg' => 'PS256', 'kid' => 'k1'], $claims) . 'x') === null);
    check('no kid rejected', validate_jwt(JWT::encode($claims, $pem1, 'RS256')) === null);
    check('kid "0" index trick rejected', validate_jwt(JWT::encode($claims, $pem1, 'RS256', '0')) === null);
    check('extra segments rejected', validate_jwt($token() . '.x') === null);
    check('garbage rejected', validate_jwt('%%%') === null && validate_jwt('') === null && validate_jwt('a.b') === null);
    check('global leeway restored', JWT::$leeway === 0);

    // ---- Key rotation and outages ----
    $resetCache();
    validate_jwt($token());
    validate_jwt($token([], 'unknown-1'));
    validate_jwt($token([], 'unknown-2'));
    check('unknown kid on fresh cache: no refetch', $wp['fetches'] === 1);
    $wp['transients'][CACHE_KEY]['time'] -= 600;
    $serve([$jwk($rsa1, 'k1'), $jwk($rsa2, 'k3')]);
    check('rotated key accepted after refetch', validate_jwt($token([], 'k3', $pem2)) === 'alice@example.com' && $wp['fetches'] === 2);
    validate_jwt($token([], 'unknown-3'));
    check('refetch throttled', $wp['fetches'] === 2);

    foreach ([new \WP_Error(), ['code' => 500, 'body' => ''], ['code' => 200, 'body' => '<html>'], ['code' => 200, 'body' => '{"keys":"x"}']] as $i => $response) {
        $resetCache();
        $wp['remote'] = $response;
        validate_jwt($token());
        validate_jwt($token());
        check("fetch failure $i cached briefly", $wp['fetches'] === 1);
    }

    // ---- Settings ----
    foreach ([
        'team.cloudflareaccess.com'             => 'team.cloudflareaccess.com',
        'https://Team.CloudflareAccess.com/'    => 'team.cloudflareaccess.com',
        ' team.cloudflareaccess.com/cdn-cgi '   => 'team.cloudflareaccess.com',
        'team.cloudflareaccess.com:8443'        => 'team.cloudflareaccess.com',
        'localhost'                             => '',
        '127.0.0.1'                             => '',
        'a b.com'                               => '',
        'javascript:alert(1)'                   => '',
        ''                                      => '',
    ] as $in => $out) {
        check("normalize_domain('$in')", normalize_domain($in) === $out);
    }

    // ---- Login flow ----
    $serve([$jwk($rsa1, 'k1')]);
    $resetCache();
    $run = function () {
        try {
            login();
            return null;
        } catch (\Redirect $r) {
            return $r->getMessage();
        }
    };
    $_REQUEST = [];
    $_COOKIE  = [];
    $_SERVER['HTTP_CF_ACCESS_JWT_ASSERTION'] = $token();
    check('login via header', $run() === 'https://site.test/wp-admin/' && $wp['cookie_for'] === 7);
    $_REQUEST = ['redirect_to' => '/wp-admin/edit.php'];
    check('redirect_to honoured', $run() === '/wp-admin/edit.php');
    $_REQUEST = ['redirect_to' => ['x']];
    check('array redirect_to ignored', $run() === 'https://site.test/wp-admin/');
    $_REQUEST = [];
    unset($_SERVER['HTTP_CF_ACCESS_JWT_ASSERTION']);
    $_COOKIE['CF_Authorization'] = $token();
    check('login via cookie fallback', $run() === 'https://site.test/wp-admin/');
    $_COOKIE = ['CF_Authorization' => ['x']];
    $wp['fetches'] = 0;
    check('array cookie ignored', $run() === null && $wp['fetches'] === 0);
    $_COOKIE = [];
    $wp['transients'] = [];
    check('no token: no remote call', $run() === null && $wp['fetches'] === 0);
    $_SERVER['HTTP_CF_ACCESS_JWT_ASSERTION'] = $token();
    $wp['logged_in'] = true;
    check('already logged in: nothing happens', $run() === null);
    $wp['logged_in'] = false;
    $_SERVER['HTTP_CF_ACCESS_JWT_ASSERTION'] = $token(['email' => 'nobody@example.com']);
    check('unknown user: no login', $run() === null);
    $wp['options']['AutoLoginWithCloudflare_redirect_login_page'] = 1;
    check('unknown user with redirect: error page', $run() === 'wp_die');
    unset($wp['options']['AutoLoginWithCloudflare_redirect_login_page']);
    $_SERVER['HTTP_CF_ACCESS_JWT_ASSERTION'] = $token();
    $wp['options']['AutoLoginWithCloudflare_aud'] = '';
    check('not configured: nothing happens', $run() === null);
    $wp['options']['AutoLoginWithCloudflare_aud'] = 'AUD1';
    $wp['options']['AutoLoginWithCloudflare_auth_domain'] = "https://$domain/";
    check('pasted URL as domain works', $run() === 'https://site.test/wp-admin/');
    $wp['options']['AutoLoginWithCloudflare_auth_domain'] = $domain;

    $logout = end($wp['hooks']['logout_redirect']);
    check('logout goes to Cloudflare Access', $logout('/x') === '/cdn-cgi/access/logout');

    // ---- Debug log ----
    $wp['transients'] = [DEBUG_LOG_KEY => array_map(fn($i) => "old$i", range(1, 99))];
    debug_log('new-entry');
    foreach ($wp['hooks']['shutdown'] as $flush) {
        $flush();
    }
    $logs = get_debug_logs();
    check('debug log capped at 100', count($logs) === 100);
    check('debug log chronological, newest kept', str_ends_with(end($logs), 'new-entry') && !in_array('old1', $logs, true));

    // ---- Migration from the original plugin ----
    $saved = $wp['options'];
    $wp['options'] = ['wpcfajal_auth_domain' => 'old.cloudflareaccess.com', 'wpcfajal_aud' => 'OLDAUD', 'wpcfajal_redirect_login_page' => 'on', 'AutoLoginWithCloudflare_aud' => 'KEEP'];
    call_user_func($wp['activation']);
    check('legacy domain migrated', get_option('AutoLoginWithCloudflare_auth_domain') === 'old.cloudflareaccess.com');
    check('existing setting not overwritten', get_option('AutoLoginWithCloudflare_aud') === 'KEEP');
    check('legacy redirect migrated', get_option('AutoLoginWithCloudflare_redirect_login_page') === 'on');
    $wp['options'] = $saved;

    check('legacy plugin not active', legacy_plugin_active() === false);
    eval('namespace Wpcfajal; function login() {}');
    $wp['fetches'] = 0;
    check('legacy plugin active: stays inactive', legacy_plugin_active() && $run() === null && $wp['fetches'] === 0);

    echo "passed $pass, failed $fail\n";
    exit($fail ? 1 : 0);
}
