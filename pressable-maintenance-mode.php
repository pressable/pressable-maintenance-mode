<?php
/*
Plugin Name: Maintenance Mode
Plugin URI: https://github.com/pressable/pressable-maintenance-mode
Description: Effortlessly enable maintenance mode on your website with customizable access rules. When activated, non-logged-in visitors or users without editing privileges are greeted with a stylish, user-friendly notice indicating that the website is undergoing maintenance.
Author: Pressable
Version: 1.0.8
Author URI: https://pressable.com/
License: GPL2
*/

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

// This condition checks whether PHP is being run from the command line interface (cli).
if ('cli' == php_sapi_name()) {
    return;
}

// Add settings link on plugin page
function maintenance_mode_settings_link($links) {
    $settings_link = '<a href="options-general.php?page=maintenance-mode-settings">Settings</a>';
    array_unshift($links, $settings_link);
    return $links;
}

// Get the custom login URLs from the settings
function maintenance_mode_get_allowed_urls() {
    $allowed_urls = array();
    $options = get_option('maintenance_mode_options');
    if (!empty($options['custom_login_urls'])) {
        $custom_urls = explode("\n", $options['custom_login_urls']);
        foreach ($custom_urls as $url) {
            $url = trim($url);
            if (!empty($url)) {
                $allowed_urls[] = $url;
            }
        }
    }
    
    return $allowed_urls;
}

// Register plugin settings
function maintenance_mode_register_settings() {
    register_setting('maintenance_mode_options', 'maintenance_mode_options', 'maintenance_mode_options_validate');
    
    add_settings_section(
        'maintenance_mode_main',
        'Maintenance Mode Settings',
        'maintenance_mode_section_text',
        'maintenance-mode-settings'
    );
    
    add_settings_field(
        'custom_login_urls',
        'Custom Login URLs',
        'maintenance_mode_custom_login_urls_input',
        'maintenance-mode-settings',
        'maintenance_mode_main'
    );
}

// Settings section text
function maintenance_mode_section_text() {
    echo '<p>Enter custom login URLs (one per line) that should be accessible during maintenance mode.</p>';
    
    // Show the login URL of the WPS Hide Login plugin if there is one
    $whl_page = get_option('whl_page');
    if (!empty($whl_page)) {
        echo '<div class="notice notice-info inline"><p>';
        echo 'Detected WPS Hide Login URL: <code>' . esc_html($whl_page) . '</code> (automatically allowed while that plugin is active)';
        echo '</p></div>';
    }
}

// Custom login URLs input field
function maintenance_mode_custom_login_urls_input() {
    $options = get_option('maintenance_mode_options');
    $value = isset($options['custom_login_urls']) ? $options['custom_login_urls'] : '';
    echo '<textarea id="custom_login_urls" name="maintenance_mode_options[custom_login_urls]" rows="5" cols="50">' . esc_textarea($value) . '</textarea>';
    echo '<p class="description">Enter one URL per line, for example /my-login. Each URL and the pages below it will be accessible during maintenance mode.</p>';
}

// Validate settings
function maintenance_mode_options_validate($input) {
    $new_input = array();
    if (isset($input['custom_login_urls'])) {
        $new_input['custom_login_urls'] = trim($input['custom_login_urls']);
    }
    return $new_input;
}

// Add settings page to menu
function maintenance_mode_add_settings_page() {
    add_options_page(
        'Maintenance Mode Settings',
        'Maintenance Mode',
        'manage_options',
        'maintenance-mode-settings',
        'maintenance_mode_settings_page'
    );
}

// Settings page content
function maintenance_mode_settings_page() {
    ?>
    <div class="wrap">
        <h1>Maintenance Mode Settings</h1>
        <form method="post" action="options.php">
            <?php
            settings_fields('maintenance_mode_options');
            do_settings_sections('maintenance-mode-settings');
            submit_button();
            ?>
        </form>
    </div>
    <?php
}

// The PHP file the web server is running. SCRIPT_FILENAME is set by the server, while REQUEST_URI, PHP_SELF
// and WordPress's $pagenow can all contain text the visitor chose.
function maintenance_mode_requested_script() {
    return basename(isset($_SERVER['SCRIPT_FILENAME']) ? $_SERVER['SCRIPT_FILENAME'] : '');
}

// Whether this request is for the login page. WPS Hide Login moves it to another address by setting $pagenow there, and
// by changing $pagenow for wp-login.php, which then shows the site's own 404 page. WordPress takes $pagenow from
// PHP_SELF, so when PHP_SELF does not name wp-login.php, a plugin set $pagenow and not the visitor.
// Without pretty permalinks that plugin also sets it when another script is requested with its slug. The address it
// gives out is served by index.php, so nothing else is accepted.
function maintenance_mode_is_login_page() {
    if ('wp-login.php' !== $GLOBALS['pagenow']) {
        return false;
    }

    $script = maintenance_mode_requested_script();

    return 'wp-login.php' === $script
        || ('index.php' === $script && false === stripos($_SERVER['PHP_SELF'], 'wp-login.php'));
}

// The requested path below the site's home URL, decoded and without slashes at either end, so empty for the home page.
// Null when the path contains dot segments, which could make it look like it starts with an allowed URL.
function maintenance_mode_relative_path($path) {
    $path = trim(rawurldecode($path), '/');
    $home = trim((string) wp_parse_url(home_url(), PHP_URL_PATH), '/');

    if (preg_match('#(^|/)\.\.?(/|$)#', $path)) {
        return null;
    }

    if ('' !== $home && 0 === strpos($path . '/', $home . '/')) {
        $path = trim(substr($path, strlen($home)), '/');
    }

    // WordPress serves /index.php/my-login as /my-login, and some permalink settings put index.php in every address.
    return (string) preg_replace('#\Aindex\.php(/+|\z)#', '', $path);
}

// Whether a REST route stays available: Jetpack's own for everyone, because WordPress.com calls them to connect
// the site, and wp/v2 for callers who are signed in (see maintenance_mode_require_rest_login).
function maintenance_mode_is_jetpack_route($route) {
    return 1 === preg_match('#\A/jetpack(-[a-z0-9-]+)?(/|\z)#', $route);
}

function maintenance_mode_is_core_route($route) {
    return 1 === preg_match('#\A/wp/v2(/|\z)#', $route);
}

// Whether the request looks like one for those REST routes. This only postpones the decision to
// maintenance_mode_check_rest_request, because the URL does not settle which route WordPress will run.
function maintenance_mode_is_rest_request($path) {
    if ('index.php' !== maintenance_mode_requested_script()) {
        return false;
    }

    $parts = explode('/' . rest_get_url_prefix() . '/', $path, 2);
    $route = isset($parts[1]) ? '/' . $parts[1] : '';

    // Without pretty permalinks, REST addresses look like /index.php?rest_route=/wp/v2/posts.
    if (isset($_GET['rest_route'])) {
        $route = $_GET['rest_route'];
    }

    return is_string($route) && (maintenance_mode_is_jetpack_route($route) || maintenance_mode_is_core_route($route));
}

// Runs once WordPress has resolved the request. A rest_route in the query string or body overrides the path, and
// without pretty permalinks the path is ignored, so the resolved route decides.
function maintenance_mode_check_rest_request($wp) {
    $route = isset($wp->query_vars['rest_route']) ? $wp->query_vars['rest_route'] : '';

    if (is_string($route) && maintenance_mode_is_jetpack_route($route)) {
        return;
    }

    if (!is_string($route) || !maintenance_mode_is_core_route($route)) {
        maintenance_mode_show_page();
    }

    // WordPress recognises application passwords and Jetpack's signed requests only while it serves the REST
    // request, so whether the caller is signed in is not known until then.
    add_filter('rest_authentication_errors', 'maintenance_mode_note_rest_authentication', 99);
    add_filter('rest_authentication_errors', 'maintenance_mode_require_rest_login', PHP_INT_MAX);
    add_filter('rest_send_nocache_headers', '__return_true');
}

// Priority 99 runs just before WordPress's cookie check, which answers true for anonymous callers as well. A true
// before it means another method, such as Jetpack's signature, accepted the request.
function maintenance_mode_note_rest_authentication($result) {
    $GLOBALS['maintenance_mode_rest_authenticated'] = true === $result;

    return $result;
}

function maintenance_mode_require_rest_login($result) {
    if (is_wp_error($result) || !empty($GLOBALS['maintenance_mode_rest_authenticated']) || is_user_logged_in()) {
        return $result;
    }

    return new WP_Error(
        'maintenance_mode',
        'This website is currently running a brief maintenance.',
        array('status' => 503)
    );
}

// The path and query string of an allowed URL, or null when it names no page of this site. An external login service
// can be listed, a copied site can still list the address it was copied from, and a line can start with # as a note.
function maintenance_mode_local_url($url) {
    $url = explode('#', $url, 2)[0];

    // An empty path would stand for the home page.
    if ('' === $url) {
        return null;
    }

    if (!preg_match('#\Ahttps?://([^/?]*)(.*)\z#is', $url, $parts)) {
        return $url;
    }

    $home = wp_parse_url(home_url());
    $home_host = $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '');

    return 0 === strcasecmp($parts[1], $home_host) ? $parts[2] : null;
}

// Finds the allowed URL that a path belongs to: the URL itself or a page below it. Returns the query arguments that
// URL names, or null when no allowed URL matches. Of several matches, the one that names the most arguments counts.
function maintenance_mode_match_allowed_url($path) {
    $path = maintenance_mode_relative_path($path);

    if (null === $path) {
        return null;
    }

    $matched = null;

    foreach (maintenance_mode_get_allowed_urls() as $url) {
        $url = maintenance_mode_local_url($url);

        if (null === $url) {
            continue;
        }

        $parts = explode('?', $url, 2);
        $allowed_path = maintenance_mode_relative_path($parts[0]);
        parse_str(isset($parts[1]) ? $parts[1] : '', $arguments);

        // An entry for the home page covers that page alone, or it would match the whole site.
        $covers_path = $path === $allowed_path
            || ('' !== (string) $allowed_path && 0 === strpos($path, $allowed_path . '/'));

        if ($covers_path && maintenance_mode_has_arguments($arguments)
            && (null === $matched || count($arguments) > count($matched))) {
            $matched = $arguments;
        }
    }

    return $matched;
}

// Depending on the permalink settings, WordPress can find content at an address below an allowed URL although it lives
// elsewhere, for example /my-login/hello-world. The content's own address decides. This runs on pre_handle_404, the
// first hook after the main query, because WordPress can answer a request for a feed before it runs the wp hook.
function maintenance_mode_check_found_content($handled) {
    global $wp_query;

    // A login plugin can make its page look singular and like a category at once, so the singular check comes first.
    if (is_singular()) {
        $is_allowed = maintenance_mode_is_allowed_post(get_queried_object());
    } elseif (is_category() || is_tag() || is_tax()) {
        // An address that names no category finds no posts, and a login plugin may still show its page there.
        $is_allowed = maintenance_mode_is_term_address(get_queried_object())
            || (!$wp_query->posts && !get_queried_object());
    } else {
        $is_allowed = true;
    }

    if (!$is_allowed) {
        maintenance_mode_show_page();
    }

    return $handled;
}

function maintenance_mode_is_allowed_post($post) {
    // Login plugins can show a page that is not stored in the database and has no address of its own.
    if (!$post instanceof WP_Post || !$post->ID || !get_post_status($post->ID)) {
        return true;
    }

    return maintenance_mode_is_allowed_address(get_permalink($post->ID));
}

// WordPress looks up categories by the last part of the path only, and that part can name several. So the category has to
// be allowed itself, and only a page number or a feed can follow its address.
function maintenance_mode_is_term_address($term) {
    global $wp_rewrite;

    $link = $term instanceof WP_Term ? get_term_link($term) : null;

    if (!is_string($link) || !maintenance_mode_is_allowed_address($link)) {
        return false;
    }

    $path = maintenance_mode_relative_path(explode('?', $_SERVER['REQUEST_URI'], 2)[0]);
    $term_path = maintenance_mode_relative_path((string) wp_parse_url($link, PHP_URL_PATH));
    $page = preg_quote($wp_rewrite->pagination_base, '#') . '/[0-9]+';
    $feed = implode('|', array_map('preg_quote', $wp_rewrite->feeds));

    return 1 === preg_match('#\A' . preg_quote($term_path, '#') . "(/($page|$feed))*\z#", $path);
}

function maintenance_mode_is_allowed_address($url) {
    return null !== maintenance_mode_match_allowed_url((string) wp_parse_url((string) $url, PHP_URL_PATH));
}

// WordPress redirects to the post it takes a request for, for example one with a similar or former name. The address
// of a hidden post would tell visitors about it.
function maintenance_mode_check_redirect($url) {
    return maintenance_mode_is_allowed_address($url) ? $url : false;
}

function maintenance_mode_has_arguments($arguments) {
    foreach ($arguments as $name => $value) {
        if (!isset($_GET[$name]) || wp_unslash($_GET[$name]) !== $value) {
            return false;
        }
    }

    return true;
}

// Activate WordPress Maintenance Mode
function wp_maintenance_mode() {
    // Allow users with edit_themes capability
    if (current_user_can('edit_themes')) {
        return;
    }

    $script = maintenance_mode_requested_script();

    // Allow XML-RPC, which Jetpack uses, scheduled tasks and the login page. None of them looks up a page of the site
    // unless another plugin makes it, as WPS Hide Login does for some requests.
    if (in_array($script, array('xmlrpc.php', 'wp-cron.php'), true) || maintenance_mode_is_login_page()) {
        add_action('parse_request', 'maintenance_mode_show_page', 0);
        return;
    }

    // Allow the admin area. Its screens ask visitors to log in, but admin-ajax.php and admin-post.php also run what
    // plugins and themes offer to visitors who are not logged in, which login plugins rely on. The database repair
    // screen is not part of is_admin() and needs no login, because a damaged database can prevent it.
    if (is_admin() || defined('WP_REPAIRING')) {
        return;
    }

    // Split at the first question mark, as WordPress does. parse_url() misreads a path that starts with two slashes.
    $path = explode('?', $_SERVER['REQUEST_URI'], 2)[0];

    if (maintenance_mode_is_rest_request($path)) {
        // Priority 0 runs before WordPress serves the REST request at 10.
        add_action('parse_request', 'maintenance_mode_check_rest_request', 0);
        return;
    }

    $arguments = maintenance_mode_match_allowed_url($path);

    if (null !== $arguments) {
        // Query arguments such as ?p=1 make WordPress show other content at the allowed address.
        add_action('parse_request', function ($wp) use ($arguments, $path) {
            // Without pretty permalinks WordPress ignores the path and shows the home page at any address.
            if (!$wp->did_permalink && '' !== maintenance_mode_relative_path($path)) {
                maintenance_mode_show_page();
            }

            $selectors = array_diff($wp->public_query_vars, array_keys($arguments), array('error'));

            if (array_intersect($selectors, array_keys($_GET + $_POST))) {
                maintenance_mode_show_page();
            }
        }, 0);
        add_filter('pre_handle_404', 'maintenance_mode_check_found_content', 0);
        add_filter('redirect_canonical', 'maintenance_mode_check_redirect', PHP_INT_MAX);
        add_filter('old_slug_redirect_url', 'maintenance_mode_check_redirect', PHP_INT_MAX);
        return;
    }

    maintenance_mode_show_page();
}

// Send the maintenance page and stop
function maintenance_mode_show_page() {
    // Send a raw HTTP header to control the cache settings for the response being sent back to the client/browser
    @header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
    // The following header is specifying cache controls as well:
    // - post-check: The freshness of the content directly after a POST request, set to 0 to prevent caching post-request.
    // - pre-check: Similar to post-check but for pre-request content freshness, also set to 0 to avoid caching.
    // The second parameter, false, indicates that this header should not replace a header previously set, which can allow multiple headers of the same type to be sent.
    @header("Cache-Control: post-check=0, pre-check=0", false);
      // The "Pragma: no-cache" header is utilized to ensure backward compatibility with HTTP/1.0 caches and clients,
    // instructing them not to cache the response as well. While generally overridden by the Cache-Control header in HTTP/1.1,
    // it's often used as an extra measure to prevent caching in older clients.
    @header("Pragma: no-cache");

    wp_die(
        '<style>
            /* Remove body border set by WordPress core wp_die */
            body {
                border: none;
            }
            
            #error-page {
                margin: 0 !important;
                width: 100%;
                max-width: 100%;
                height: 100vh;
                display: flex;
                justify-content: center;
                align-items: center;
                padding: 0;
                background-color: #3454D1;
            }

            /* unvisited link */
            a:link {
                color: #FFFFFF;
                text-decoration: underline;
            }

            /* visited link */
            a:visited {
                color: #FFFFFF;
                text-decoration: underline;
            }

            /* mouse over link */
            a:hover {
                color: #FFFFFF;
            }

            /* selected link */
            a:active {
                color: #FFFFFF;
                text-decoration: underline;
            }

            .press-maintenance {
                display: flex;
                flex-wrap: wrap;
                justify-content: center;
                align-items: center;
                padding: 0 1em;
            }

            .press-maintenance h1 {
                border: none;
                font-size: 3em;
                color: #ffffff;
                text-align: center;
            }

            .press-maintenance p {
                font-size: 1.4em !important;
                margin-top: 10px !important;
                color: #ffffff;
                text-align: center;
            }

            .spinner {
                -webkit-animation: rotate 2s linear infinite;
                        animation: rotate 2s linear infinite;
                z-index: 2;
                position: relative;
                width: 50px;
                height: 50px;
              }
              .spinner .path {
                stroke: #93bfec;
                stroke-linecap: round;
                -webkit-animation: dash 1.5s ease-in-out infinite;
                        animation: dash 1.5s ease-in-out infinite;
              }
              
              @-webkit-keyframes rotate {
                100% {
                  transform: rotate(360deg);
                }
              }
              
              @keyframes rotate {
                100% {
                  transform: rotate(360deg);
                }
              }
              @-webkit-keyframes dash {
                0% {
                  stroke-dasharray: 1, 150;
                  stroke-dashoffset: 0;
                }
                50% {
                  stroke-dasharray: 90, 150;
                  stroke-dashoffset: -35;
                }
                100% {
                  stroke-dasharray: 90, 150;
                  stroke-dashoffset: -124;
                }
              }
              @keyframes dash {
                0% {
                  stroke-dasharray: 1, 150;
                  stroke-dashoffset: 0;
                }
                50% {
                  stroke-dasharray: 90, 150;
                  stroke-dashoffset: -35;
                }
                100% {
                  stroke-dasharray: 90, 150;
                  stroke-dashoffset: -124;
                }
              }
        </style>

        <div class="press-maintenance">
            <div>
                <h1>We will be right back!</h1>
                <p>This website is currently running a brief maintenance.</p>
                <div style="margin: 2em auto;text-align:center;">
                    <svg class="spinner" viewBox="0 0 50 50">
                        <circle class="path" cx="25" cy="25" r="20" fill="none" stroke-width="5"></circle>
                    </svg>
                </div>
            </div>
        </div>',
        'Maintenance Mode', // Custom title for wp_die page
        array('response' => 503)
    );
}

// Initialize the plugin
function maintenance_mode_init() {
    // Add settings link after plugin is loaded
    add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'maintenance_mode_settings_link');
    
    // Add settings page
    add_action('admin_init', 'maintenance_mode_register_settings');
    add_action('admin_menu', 'maintenance_mode_add_settings_page');
    
    // Add maintenance mode check
    // Most requests are refused here, before WordPress looks up any content. The ones it cannot decide yet, such as
    // REST requests, are checked again on later hooks.
    add_action('init', 'wp_maintenance_mode', 0);
}
add_action('plugins_loaded', 'maintenance_mode_init');
