<?php
/*
 +--------------------------------------------------------------------+
 | Copyright CiviCRM LLC. All rights reserved.                        |
 |                                                                    |
 | This work is published under the GNU AGPLv3 license with some      |
 | permitted exceptions and without any warranty. For full license    |
 | and copyright information, see https://civicrm.org/licensing       |
 +--------------------------------------------------------------------+
 */

/**
 *
 * @package CRM
 * @copyright CiviCRM LLC https://civicrm.org/licensing
 *
 */

// This file must not accessed directly.
if (!defined('ABSPATH')) {
  exit;
}

/**
 * Lazy Boot class.
 *
 * By default CiviCRM is initialized on every WordPress request, even pages that
 * never touch CiviCRM, mostly to read the "wpBasePage" setting for the Clean
 * URL rewrite rule. That costs a full framework bootstrap (tens of ms, plus a
 * session write for logged-in users) on every page view.
 *
 * When enabled, plain front-end page views skip that bootstrap:
 *
 * - The Base Page comes from the stored Base Page ID ("civicrm_basepage_id"),
 *   which CiviCRM_For_WordPress_Basepage keeps in step with the Base Page.
 * - The Base Page, Shortcodes and user sync already call initialize() when
 *   they need CiviCRM.
 * - Anything else that touches a CiviCRM class triggers a fallback autoloader,
 *   which initializes CiviCRM and then loads the class.
 *
 * A "wpBasePage" changed outside wp-admin (WP-CLI, the API, or pinned in
 * civicrm.settings.php) does not clear the stored ID: the next request that
 * initializes CiviCRM on a site (e.g. wp-admin) finds the mismatch, stores
 * the new ID and flushes the rewrite rules there.
 *
 * Needs CiviCRM core in the plugin's "civicrm" directory, with its "vendor" and
 * "packages" folders (the standard install): the fallback autoloader loads
 * classes from there before initializing.
 *
 * Opt in with `define('CIVICRM_WP_LAZY_BOOT', TRUE);` in wp-config.php (or the
 * "civicrm/lazy_boot/enabled" filter from a must-use plugin). wp-admin, AJAX,
 * REST, cron, WP-CLI, XML-RPC, login, non-GET requests and CiviCRM's own URLs
 * always initialize as before: code on those paths commonly checks for CiviCRM
 * functions without calling civicrm_initialize().
 *
 * @since 6.x
 */
class CiviCRM_For_WordPress_Lazy_Boot {

  /**
   * @var bool|null
   * Whether initialization is deferred on this request (NULL until decided).
   * @since 6.x
   * @access private
   */
  private $active = NULL;

  /**
   * @var bool
   * Re-entrancy guard for the fallback autoloader.
   * @since 6.x
   * @access private
   */
  private $booting = FALSE;

  /**
   * @var bool
   * Whether CiviCRM's class loaders are available for preloading.
   * @since 6.x
   * @access private
   */
  private $loaders_ready = FALSE;

  /**
   * @var array
   * Classes load_class() is currently loading.
   * @since 6.x
   * @access private
   */
  private $loading = [];

  /**
   * Whether CiviCRM initialization is deferred on this request.
   *
   * Decided once, on first call (from the "init" hook), and memoized.
   *
   * @since 6.x
   *
   * @return bool
   */
  public function is_active() {

    if ($this->active !== NULL) {
      return $this->active;
    }
    $this->active = FALSE;

    $enabled = defined('CIVICRM_WP_LAZY_BOOT') && CIVICRM_WP_LAZY_BOOT;

    /**
     * Filters whether lazy boot is enabled on this site.
     *
     * @since 6.x
     *
     * @param bool $enabled Default: the CIVICRM_WP_LAZY_BOOT constant.
     */
    if (!apply_filters('civicrm/lazy_boot/enabled', $enabled)) {
      return FALSE;
    }

    // Cheap checks first: wp-admin, AJAX, cron, CLI etc. never defer.
    $context = $this->request_context();
    if (!self::context_is_front_end($context)) {
      return FALSE;
    }

    // Needs Clean URLs (the rewrite rules are only flushed when they are on),
    // a known Base Page, and the rewrite rules must be up to date.
    if (!CIVICRM_INSTALLED || !get_option('permalink_structure') || get_option('civicrm_rules_flushed') !== 'true') {
      return FALSE;
    }
    $basepage = $this->basepage();
    if ($basepage === NULL) {
      return FALSE;
    }
    $slug = get_page_uri($basepage);
    if (!self::core_is_standard_layout()) {
      return FALSE;
    }

    $basepage_path = (string) wp_parse_url(home_url('/' . $slug . '/'), PHP_URL_PATH);
    $eligible = self::request_is_eligible($this->server(), $context, $basepage_path, rest_get_url_prefix());

    /**
     * Filters whether this request defers CiviCRM initialization.
     *
     * Return FALSE to initialize as usual, e.g. for paths where site code
     * expects CiviCRM to be loaded without calling civicrm_initialize().
     *
     * @since 6.x
     *
     * @param bool $eligible Whether the request qualifies by default.
     * @param string $slug The Base Page path, e.g. "civicrm".
     */
    $this->active = (bool) apply_filters('civicrm/lazy_boot/defer', $eligible, $slug);

    if ($this->active) {
      // Appended, so it only runs for classes no other autoloader found.
      spl_autoload_register([$this, 'autoload']);
    }

    return $this->active;

  }

  /**
   * Whether a request is a plain front-end page view that can defer CiviCRM.
   *
   * Pure function of its arguments, so it can be tested without WordPress.
   *
   * @since 6.x
   *
   * @param array $server The $_SERVER array.
   * @param array $context Keys: is_admin, doing_ajax, doing_cron, cli, xmlrpc, pagenow.
   * @param string $basepage_path URL path of the Base Page, e.g. "/civicrm/" or "/blog2/civicrm/".
   * @param string $rest_prefix The REST URL prefix, e.g. "wp-json".
   * @return bool
   */
  public static function request_is_eligible(array $server, array $context, $basepage_path, $rest_prefix = 'wp-json') {

    if (!self::context_is_front_end($context)) {
      return FALSE;
    }

    $method = strtoupper((string) (isset($server['REQUEST_METHOD']) ? $server['REQUEST_METHOD'] : 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
      return FALSE;
    }

    $uri = (string) (isset($server['REQUEST_URI']) ? $server['REQUEST_URI'] : '');
    $query = (string) (isset($server['QUERY_STRING']) ? $server['QUERY_STRING'] : '');
    // PATHINFO permalinks ("/index.php/civicrm/...") match rules without it.
    $path = strtolower(rawurldecode((string) parse_url($uri, PHP_URL_PATH)));
    $path = (string) preg_replace('#/index\.php(?=/|$)#', '', $path, 1);

    if (self::request_is_rest($server, $rest_prefix)) {
      return FALSE;
    }

    // CiviCRM's own URLs: the Base Page (clean or not) and legacy query vars.
    $basepage = strtolower(rtrim($basepage_path, '/'));
    if ($basepage !== '' && ($path === $basepage || strpos($path, $basepage . '/') === 0)) {
      return FALSE;
    }
    if (preg_match('#(?:^|&)(?:civiwp|page)=civicrm(?:&|$)#i', $query) || preg_match('#(?:^|&)q=civicrm(?:%2f|/|&|$)#i', $query)) {
      return FALSE;
    }

    return TRUE;

  }

  /**
   * The request context request_is_eligible() classifies.
   *
   * @since 6.x
   *
   * @return array Keys: is_admin, doing_ajax, doing_cron, cli, xmlrpc, pagenow.
   */
  protected function request_context() {
    return [
      'is_admin' => is_admin(),
      'doing_ajax' => wp_doing_ajax(),
      'doing_cron' => wp_doing_cron(),
      'cli' => (defined('WP_CLI') && WP_CLI) || PHP_SAPI === 'cli',
      'xmlrpc' => defined('XMLRPC_REQUEST') && XMLRPC_REQUEST,
      'pagenow' => isset($GLOBALS['pagenow']) ? $GLOBALS['pagenow'] : '',
    ];
  }

  /**
   * The server variables of this request.
   *
   * @since 6.x
   *
   * @return array
   */
  protected function server() {
    return $_SERVER;
  }

  /**
   * Whether the request context is a front-end page view (not wp-admin, AJAX,
   * cron, CLI, XML-RPC or the login page).
   *
   * @since 6.x
   *
   * @param array $context Keys: is_admin, doing_ajax, doing_cron, cli, xmlrpc, pagenow.
   * @return bool
   */
  private static function context_is_front_end(array $context) {
    foreach (['is_admin', 'doing_ajax', 'doing_cron', 'cli', 'xmlrpc'] as $flag) {
      if (!empty($context[$flag])) {
        return FALSE;
      }
    }
    return !isset($context['pagenow']) || $context['pagenow'] !== 'wp-login.php';
  }

  /**
   * Whether a request is a WordPress REST request.
   *
   * REST_REQUEST is not defined until "parse_request", after "init". Matches
   * the prefix as a path segment anywhere, so subdirectory sites are covered;
   * a false match only means CiviCRM initializes as usual.
   *
   * @since 6.x
   *
   * @param array $server The $_SERVER array.
   * @param string $rest_prefix The REST URL prefix, e.g. "wp-json".
   * @return bool
   */
  public static function request_is_rest(array $server, $rest_prefix = 'wp-json') {
    $uri = (string) (isset($server['REQUEST_URI']) ? $server['REQUEST_URI'] : '');
    $query = (string) (isset($server['QUERY_STRING']) ? $server['QUERY_STRING'] : '');
    $path = strtolower(rawurldecode((string) parse_url($uri, PHP_URL_PATH)));
    $rest = '/' . strtolower(trim((string) $rest_prefix, '/'));
    return strpos($path . '/', $rest . '/') !== FALSE || preg_match('#(?:^|&)rest_route=#', $query) === 1;
  }

  /**
   * Whether CiviCRM core is in the plugin's own "civicrm" directory, with the
   * class loaders and packages the fallback autoloader preloads from.
   *
   * @since 6.x
   *
   * @return bool
   */
  private static function core_is_standard_layout() {
    $root = CIVICRM_PLUGIN_DIR . 'civicrm';
    return is_file($root . '/CRM/Core/ClassLoader.php')
      && is_file($root . '/vendor/autoload.php')
      && is_dir($root . '/packages');
  }

  /**
   * Whether a class name belongs to CiviCRM core or an extension.
   *
   * @since 6.x
   *
   * @param string $class The class name.
   * @return bool
   */
  public static function is_civicrm_class($class) {
    $class = ltrim((string) $class, '\\');
    return $class === 'Civi'
      || strncmp($class, 'CRM_', 4) === 0
      || strncmp($class, 'Civi\\', 5) === 0
      || strncmp($class, 'api\\v4\\', 7) === 0;
  }

  /**
   * Gets this site's Base Page from the stored Base Page ID, if there is one.
   *
   * @since 6.x
   *
   * @return WP_Post|null
   */
  public function basepage() {
    $basepage_id = civi_wp()->basepage->id_option_get();
    if ($basepage_id === 0) {
      return NULL;
    }
    $basepage = get_post($basepage_id);
    if (!($basepage instanceof WP_Post) || $basepage->post_type !== 'page' || $basepage->post_status === 'trash') {
      return NULL;
    }
    return $basepage;
  }

  /**
   * Forgets the stored Base Page on every site of a multisite network.
   *
   * Called when the "wpBasePage" setting is saved, after the current site has
   * forgotten it. Sites can share a CiviCRM domain (and so the setting), and
   * a lazy boot request does not check the setting, so every site must
   * initialize CiviCRM once to store its Base Page ID and flush its rules.
   *
   * @since 6.x
   */
  public function forget_basepage() {
    if (!is_multisite()) {
      return;
    }
    // Clear both: while its rules are flagged as flushed, a site keeps lazy
    // booting with the Base Page it has stored.
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site_id) {
      delete_blog_option($site_id, CiviCRM_For_WordPress_Basepage::ID_OPTION);
      delete_blog_option($site_id, 'civicrm_rules_flushed');
    }
  }

  /**
   * Fallback autoloader: initialize CiviCRM the first time one of its classes
   * is requested on a deferred request, then load that class.
   *
   * @since 6.x
   *
   * @param string $class The class name.
   */
  public function autoload($class) {

    if (!self::is_civicrm_class($class)) {
      return;
    }

    // Stand down once any initialization has started (ours or a direct
    // civicrm_initialize() call): CiviCRM's own loaders take over from there.
    if (did_action('civicrm_before_settings_file_load') || did_action('civicrm_initialized')) {
      return;
    }

    // A parent class or interface of the class being preloaded below.
    if ($this->booting) {
      $this->load_class($class);
      return;
    }

    $this->booting = TRUE;
    $preloaded = FALSE;
    try {

      // Define the class before initializing: PHP will not re-enter the
      // autoloader for a class it is already autoloading, and initialization
      // itself uses some (e.g. "Civi", "CRM_Utils_System", Container).
      $preloaded = $this->load_class($class);

      /**
       * Fires before CiviCRM is initialized on demand on a deferred request.
       *
       * @since 6.x
       *
       * @param string $class The class that triggered initialization.
       */
      do_action('civicrm/lazy_boot/on_demand', $class);

      if (!civi_wp()->initialize()) {
        return;
      }

    }
    finally {
      $this->booting = FALSE;
    }

    // Extension classes are only findable after initialize(). Core Composer
    // classes were preloaded above — do not load them again.
    if (!$preloaded && !self::class_is_defined($class)) {
      $this->load_class($class);
    }

  }

  /**
   * Loads a CiviCRM class with CiviCRM's own loaders, without initializing.
   *
   * Core classes only need the Composer autoloader ("Civi", "Civi\*") and the
   * CiviCRM class loader plus include path ("CRM_*"); initialization registers
   * the same ones. Extension classes are not found until CiviCRM is initialized.
   *
   * @since 6.x
   *
   * @param string $class The class name.
   * @return bool
   *   TRUE if Composer supplied the class file (or it was already defined).
   *   FALSE if only ClassLoader / extension loaders might find it.
   */
  private function load_class($class) {

    if (self::class_is_defined($class)) {
      return TRUE;
    }

    // Re-entrancy: parent classes during a preload call back into here.
    if (isset($this->loading[$class])) {
      return FALSE;
    }
    $this->loading[$class] = TRUE;

    try {

      $root = CIVICRM_PLUGIN_DIR . 'civicrm';
      // is_active() checked this layout.
      if (!$this->loaders_ready) {
        require_once $root . '/vendor/autoload.php';
        require_once $root . '/CRM/Core/ClassLoader.php';
        set_include_path($root . PATH_SEPARATOR . $root . '/packages' . PATH_SEPARATOR . get_include_path());
        $this->loaders_ready = TRUE;
      }

      // Prefer findFile()+require_once over ClassLoader::loadClass()/include().
      // include() is not idempotent; require_once is. realpath() keeps the
      // "once" table aligned with other loaders.
      foreach (spl_autoload_functions() as $autoloader) {
        if (is_array($autoloader) && isset($autoloader[0]) && $autoloader[0] instanceof \Composer\Autoload\ClassLoader) {
          $file = $autoloader[0]->findFile($class);
          if ($file) {
            $real_file = realpath($file) ?: $file;
            require_once $real_file;
            return TRUE;
          }
        }
      }

      // CRM_* (and similar) — ClassLoader uses require_once already.
      CRM_Core_ClassLoader::singleton()->loadClass($class);
      if (self::class_is_defined($class)) {
        return TRUE;
      }

      // Extension / pathload autoloaders — only after initialize(). During
      // pre-initialize preload, skip spl_autoload_call(): it would invoke
      // Composer's include() and re-enter this autoloader.
      if (!$this->booting) {
        spl_autoload_call($class);
      }

      return self::class_is_defined($class);

    }
    finally {
      unset($this->loading[$class]);
    }

  }

  /**
   * Whether a class, interface, trait or enum is defined, without autoloading.
   *
   * @since 6.x
   *
   * @param string $class The class name.
   * @return bool
   */
  private static function class_is_defined($class) {
    $class = ltrim((string) $class, '\\');
    return class_exists($class, FALSE)
      || interface_exists($class, FALSE)
      || trait_exists($class, FALSE)
      || (function_exists('enum_exists') && enum_exists($class, FALSE));
  }

}
