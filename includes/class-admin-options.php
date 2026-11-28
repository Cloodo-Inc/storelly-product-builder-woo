<?php
if (!defined('ABSPATH')) {
    exit;
}
if (!class_exists('SPBWC_Storelly_PB_Admin_Options')) {
    class SPBWC_Storelly_PB_Admin_Options {
        protected static $instance;
        private const CACHE_GROUP = 'spbwc_product_builder';
        private const CACHE_TTL   = 900; // 15 minutes.
        public function __construct() {
            //todo something
        }
        public static function instance() {
            if (is_null(self::$instance)) {
                self::$instance = new self();
            }
            return self::$instance;
        }
        public function spbwc_init() {
            if (is_admin()) {
                $this->spbwc_ajax();
            }
            // Create a menu for the Product builder
            add_action('spbwc_pb_menu', array($this, 'spbwc_tab_menu'));
            add_action('spbwc_create_tables', array($this, 'spbwc_create_options_table'));
            add_action('admin_enqueue_scripts', array($this, 'spbwc_admin_enqueue_scripts'));
            add_action('add_meta_boxes', array($this, 'spbwc_add_meta_boxes'), 35);
            // Success notices on the product edit screen after Save&back / Swap / Unlink.
            add_action('admin_notices', array($this, 'spbwc_product_admin_notices'));
            // Add options design in Order WC
            add_action('add_meta_boxes', array($this, 'spbwc_add_design_box'), 38);
            add_action('save_post', array($this, 'spbwc_save_product_option'));

            // Alter the product thumbnail in order
            add_filter('woocommerce_spbwc_admin_order_item_thumbnail', array($this, 'spbwc_admin_order_item_thumbnail'), 50, 3);
            //Hide some price option data in order
            add_filter('woocommerce_hidden_order_itemmeta', array($this, 'spbwc_hidden_custom_order_item_metada'));
             //Add title page
            add_filter( 'display_post_states', array( $this, 'spbwc_add_display_post_states' ), 10, 2 );
            // REST API — Pricing Options grid (GET, read-only, faster than admin-ajax.php).
            add_action( 'rest_api_init', array( $this, 'spbwc_register_rest_routes' ) );
            // Menu badge cache (Custom Orders to fulfil): drop it when an order moves.
            add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'flush_custom_order_count' ) );
            add_action( 'woocommerce_new_order', array( __CLASS__, 'flush_custom_order_count' ) );
        }
        public function spbwc_ajax() {
            $ajax_events = array(
                'spbwc_download_option_image'   => true,
                'spbwc_get_media_full_size_url'  => true,
                'spbwc_add_google_font'          => true,
                'spbwc_download_order_designs'   => true,
                // Custom font upload/delete (admin only)
                'spbwc_upload_custom_font'       => false,
                'spbwc_delete_custom_font'       => false,
                // License management AJAX actions
                'spbwc_license_activate'         => false, // admin only
                'spbwc_license_sync'             => false, // admin only
                'spbwc_save_api_keys'            => false, // admin only — manual API-key link (Account & Plan ▸ Advanced)
                // Products page AJAX pagination
                'spbwc_load_products'            => false, // admin only
                // Pricing-option list page: re-render grid on filter/search/paginate
                'spbwc_list_options_html'        => false, // admin only
                // Pricing-option row actions
                'spbwc_trash_option'             => false, // admin only
                'spbwc_duplicate_option'         => false, // admin only
                'spbwc_publish_option_ajax'      => false, // admin only — toggle published
                // Edit-option page: save without full reload
                'spbwc_save_option_ajax'         => false, // admin only
                // List page: inline rename + bulk operations
                'spbwc_rename_option'            => false, // admin only
                'spbwc_bulk_options'             => false, // admin only
                // Linked Product metabox: repoint / clear the product→option pointer
                'spbwc_swap_product_option'      => false, // admin only
                'spbwc_unlink_product_option'    => false, // admin only
                // Overview: refresh the Storelly stats after the page has painted (A11)
                'spbwc_overview_stats'           => false, // admin only
            );
            foreach ($ajax_events as $ajax_event => $nopriv) {
                add_action('wp_ajax_' . $ajax_event, array($this, $ajax_event));
                if ($nopriv) {
                    // AJAX can be used for frontend ajax requests
                    add_action('wp_ajax_nopriv_' . $ajax_event, array($this, $ajax_event));
                }
            }
        }
        protected function spbwc_cache_key_option($option_id) {
            return 'spbwc_option_' . absint($option_id);
        }
        protected function spbwc_extract_product_ids_from_option($option) {
            if (empty($option) || !is_array($option) || !isset($option['product_ids'])) {
                return array();
            }
            $product_ids = maybe_unserialize($option['product_ids']);
            if (!is_array($product_ids)) {
                return array();
            }
            $product_ids = array_map('absint', $product_ids);
            return array_filter(array_unique($product_ids));
        }
        protected function spbwc_extract_product_cats_from_option($option) {
            if (empty($option) || !is_array($option) || !isset($option['product_cats'])) {
                return array();
            }
            $product_cats = maybe_unserialize($option['product_cats']);
            if (!is_array($product_cats)) {
                return array();
            }
            $product_cats = array_map('absint', $product_cats);
            return array_filter(array_unique($product_cats));
        }
        public function spbwc_flush_option_caches($option_id = 0, $product_ids = array()) {
            if ($option_id > 0) {
                wp_cache_delete($this->spbwc_cache_key_option($option_id), self::CACHE_GROUP);
            }
            wp_cache_delete('spbwc_published_options', self::CACHE_GROUP);

            global $wpdb; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Global variable $wpdb.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk clearing transients via prefix.
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                    '_transient_spbwc_product_builder_%',
                    '_transient_timeout_spbwc_product_builder_%'
                )
            );
        }
        private function spbwc_get_mapped_product_ids() {
            $mapped = array();
            foreach ( (array) $this->spbwc_get_cached_published_options() as $opt ) {
                if ( 'p' === ( isset( $opt['apply_for'] ) ? $opt['apply_for'] : 'p' ) ) {
                    foreach ( $this->spbwc_extract_product_ids_from_option( $opt ) as $pid ) {
                        $mapped[ $pid ] = true;
                    }
                }
            }
            return array_keys( $mapped );
        }
        protected function spbwc_get_cached_published_options() {
            $cache_key = 'spbwc_published_options';
            $cached    = wp_cache_get($cache_key, self::CACHE_GROUP);
            if (false !== $cached) {
                return $cached;
            }
            global $wpdb; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Global variable $wpdb.
            $table_name = $wpdb->prefix . 'storelly_product_builder_options';
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table read cached immediately below.
            $options = $wpdb->get_results($wpdb->prepare("SELECT id, product_ids, apply_for, product_cats FROM {$table_name} WHERE published = %d", 1), ARRAY_A);
            if (!is_array($options)) {
                $options = array();
            }
            wp_cache_set($cache_key, $options, self::CACHE_GROUP, self::CACHE_TTL);
            return $options;
        }
        public function spbwc_add_display_post_states( $post_states, $post ){
            
            if (SPBWC_Storelly_PB_Util::spbwc_get_page_id('product_builder') === $post->ID ) {
                $post_states['spbwc_product_builder_page'] = esc_html__( 'Storelly Product builder Page', 'storelly-product-builder-for-woocommerce' );
            }
            return $post_states;
        }
        public function spbwc_add_design_box() {
            $cot_class = 'Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\CustomOrdersTableController';

            if ( class_exists( $cot_class ) ) {
                $controller = wc_get_container()->get( $cot_class );

                if ( $controller && $controller->custom_orders_table_usage_is_enabled() ) {
                    $screen = wc_get_page_screen_id( 'shop-order' );
                } else {
                    $screen = 'shop_order';
                }

            } else {
                $screen = 'shop_order';
            }

            add_meta_box(
                'spbwc_product_builder_design',
                esc_html__( 'Product builder designs', 'storelly-product-builder-for-woocommerce' ),
                array( $this, 'spbwc_product_builder_design' ),
                $screen,
                'side',
                'default'
            );
        }
       public function spbwc_product_builder_design($post = null) {
            // Lấy order id (WC new Orders screen passes id via URL)
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin read-only context.
            $order_id = absint( isset( $_GET['id'] ) ? wp_unslash( $_GET['id'] ) : 0 );

            // Nếu bạn vẫn ở context cũ (meta box truyền $post), fallback:
            if ( ! $order_id && is_object( $post ) && property_exists( $post, 'ID' ) ) {
                $order_id = absint( $post->ID );
            }

            if ( ! $order_id ) {
                echo '<p>Order ID not found.</p>';
                return;
            }

            $order = wc_get_order( $order_id );

            if ( ! $order ) {
                echo '<p>Order not found.</p>';
                return;
            }

            // LẤY DỮ LIỆU TRƯỚC KHI INCLUDE
            $order_id    = $order->get_id();
            $order_items = $order->get_items(); // <- chắc chắn có

            // Pass sang view bằng include (biến hiện có trong scope của file được include)
            include_once( SPBWC_PB_PLUGIN_DIR . 'views/box-order-metadata.php' );
        }
        public function spbwc_get_media_full_size_url() {
            if (!current_user_can('upload_files')) {
                wp_send_json_error(array('mes' => esc_html__('You do not have permission.', 'storelly-product-builder-for-woocommerce')));
            }
            $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
            if ( ! $nonce || ! wp_verify_nonce( $nonce, 'spbwc_save_design_action' ) ) {
                wp_die( esc_html__( 'Security error.', 'storelly-product-builder-for-woocommerce' ) );
            }
            $result = array(
                'flag'      => 1,
                'images'    => array()
            );
            // Nonce checked above in spbwc_get_media_full_size_url.
            $raw_images = isset($_POST['images']) ? wp_unslash($_POST['images']) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above. Input sanitized via array_map('absint') immediately after.
            $images     = is_array( $raw_images ) ? array_map( 'absint', $raw_images ) : array();
            if ( ! empty( $images ) ) {
                foreach ( $images as $key => $image_id ) {
                    $image_id = absint( $image_id );
                    if ( $image_id ) {
                        $result['images'][ $key ] = esc_url( wp_get_attachment_url( $image_id ) );
                    }
                }
            }
            // flag stays 1 even when images is empty (export with no media is still valid)
            echo wp_json_encode($result); // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON of absint IDs / esc_url() attachment URLs.
            wp_die();
        }
        public function spbwc_download_option_image() { 
            if (!current_user_can('upload_files')) {
                wp_send_json_error(array('mes' => esc_html__('You do not have permission.', 'storelly-product-builder-for-woocommerce')));
            }
            $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
            if ( ! $nonce || ! wp_verify_nonce( $nonce, 'spbwc_save_design_action' ) ) {
                wp_die( esc_html__( 'Security error.', 'storelly-product-builder-for-woocommerce' ) );
            }
            $result = array(
                'flag'      => 1,
                'image'     => array()
            );
            $url = isset($_POST['image']) ? esc_url_raw(wp_unslash($_POST['image'])) : '';
            
            require_once(SPBWC_PB_PLUGIN_DIR . 'includes/class-download-image.php');
            if (strpos($url, get_site_url()) > -1) {
                $result['image'] = array(
                    'current_site'  => 1
                );
            } else {
                $download_remote_image = new SPBWC_Storelly_PB_Download_Image($url, array());
                $attachment_id = $download_remote_image->download();
                if ($attachment_id) {
                    $result['image'] = array(
                        'current_site'  => 0,
                        'id'            => $attachment_id
                    );
                } else {
                    $result['flag'] = 0;
                }
            }
            echo wp_json_encode($result); // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON of absint IDs / esc_url() attachment URLs.
            wp_die();
        }
        public function spbwc_tab_menu() {
            if (current_user_can('spbwc_manage_product_builder') && current_user_can('manage_woocommerce')) {
                add_menu_page(
                    'Storelly Builder',
                    'Storelly Builder',
                    'spbwc_manage_product_builder',
                    SPBWC_PB_OVERVIEW_SLUG,
                    array($this, 'spbwc_overview'),
                    SPBWC_PB_ASSETS_URL . 'images/logo.png',
                    // Surface Storelly in the commerce cluster, right below WooCommerce
                    // (its top-level menu sits at 55.5) instead of at the very bottom
                    // beneath Settings. WP 5.3+ auto-nudges on position collisions.
                    '55.9'
                );
                // Set Overview as the first child of the main menu slug to prevent double entries
                add_submenu_page(
                    SPBWC_PB_OVERVIEW_SLUG,
                    esc_html__('Overview Dashboard', 'storelly-product-builder-for-woocommerce'),
                    esc_html__('Overview Dashboard', 'storelly-product-builder-for-woocommerce'),
                    'manage_options',
                    SPBWC_PB_OVERVIEW_SLUG,
                    array($this, 'spbwc_overview')
                );
                add_submenu_page(
                    SPBWC_PB_OVERVIEW_SLUG,
                    esc_html__('Settings', 'storelly-product-builder-for-woocommerce'),
                    esc_html__('Settings', 'storelly-product-builder-for-woocommerce'),
                    'manage_options',
                    SPBWC_PB_OPTIONS_SLUG,
                    array($this, 'spbwc_settings')
                );
                add_submenu_page(
                    SPBWC_PB_OVERVIEW_SLUG,
                    esc_html__('Pricing Options', 'storelly-product-builder-for-woocommerce'),
                    esc_html__('Pricing Options', 'storelly-product-builder-for-woocommerce'),
                    'manage_options',
                    SPBWC_PB_BUILDER_SLUG,
                    array($this, 'spbwc_product_builder_options')
                );
                add_submenu_page(
                    SPBWC_PB_OVERVIEW_SLUG,
                    esc_html__('Visual Builder', 'storelly-product-builder-for-woocommerce'),
                    esc_html__('Visual Builder', 'storelly-product-builder-for-woocommerce'),
                    'manage_options',
                    SPBWC_PB_VISUAL_BUILDER_SLUG,
                    array($this, 'spbwc_visual_builder')
                );
                add_submenu_page(
                    SPBWC_PB_OVERVIEW_SLUG,
                    esc_html__('Linked Products', 'storelly-product-builder-for-woocommerce'),
                    esc_html__('Linked Products', 'storelly-product-builder-for-woocommerce'),
                    'manage_options',
                    SPBWC_PB_PRODUCTS_SLUG,
                    array($this, 'spbwc_products_manager')
                );
                // Same bubble as Quotes and B2B: custom orders paid and waiting to be made.
                $spbwc_orders_menu_title = esc_html__('Custom Orders', 'storelly-product-builder-for-woocommerce');
                $spbwc_orders_to_fulfil  = self::count_custom_orders_to_fulfil();
                if ( $spbwc_orders_to_fulfil > 0 ) {
                    $spbwc_orders_menu_title .= ' <span class="awaiting-mod"><span class="pending-count">' . esc_html( number_format_i18n( $spbwc_orders_to_fulfil ) ) . '</span></span>';
                }
                add_submenu_page(
                    SPBWC_PB_OVERVIEW_SLUG,
                    esc_html__('Custom Orders', 'storelly-product-builder-for-woocommerce'),
                    $spbwc_orders_menu_title,
                    'manage_options',
                    SPBWC_PB_ORDERS_SLUG,
                    array($this, 'spbwc_orders_manager')
                );
                add_submenu_page(
                    SPBWC_PB_OVERVIEW_SLUG,
                    esc_html__('Quote Settings', 'storelly-product-builder-for-woocommerce'),
                    esc_html__('Quote Settings', 'storelly-product-builder-for-woocommerce'),
                    'manage_options',
                    SPBWC_PB_QUOTES_SLUG,
                    array($this, 'spbwc_quotes_manager')
                );
                // License submenu
                add_submenu_page(
                    SPBWC_PB_OVERVIEW_SLUG,
                    esc_html__('License Plan', 'storelly-product-builder-for-woocommerce'),
                    esc_html__('License Plan', 'storelly-product-builder-for-woocommerce'),
                    'manage_options',
                    SPBWC_PB_LICENSE_SLUG,
                    array($this, 'spbwc_license_page')
                );
                add_submenu_page(
                    SPBWC_PB_OVERVIEW_SLUG,
                    esc_html__('Custom Fonts', 'storelly-product-builder-for-woocommerce'),
                    esc_html__('Custom Fonts', 'storelly-product-builder-for-woocommerce'),
                    'manage_options',
                    SPBWC_PB_OPTIONS_SLUG . '/manager-fonts',
                    array($this, 'spbwc_manager_fonts')
                );
                // Setup Wizard — show a "steps remaining" bubble in the menu
                // (same markup as the Quotes count) so an unfinished setup is
                // visible at a glance. Clears to no bubble once the required
                // steps (an option group + a linked product) are done.
                $spbwc_setup_pending = 0;
                if ( class_exists( 'SPBWC_Onboarding' ) ) {
                    if ( SPBWC_Onboarding::count_option_sets() < 1 ) {
                        $spbwc_setup_pending++;
                    }
                    if ( SPBWC_Onboarding::count_linked_products() < 1 ) {
                        $spbwc_setup_pending++;
                    }
                }
                $spbwc_setup_menu_title = esc_html__('Setup Wizard', 'storelly-product-builder-for-woocommerce');
                if ( $spbwc_setup_pending > 0 ) {
                    $spbwc_setup_menu_title .= ' <span class="awaiting-mod"><span class="pending-count">' . esc_html( number_format_i18n( $spbwc_setup_pending ) ) . '</span></span>';
                }
                add_submenu_page(
                    SPBWC_PB_OVERVIEW_SLUG,
                    esc_html__('Setup Wizard', 'storelly-product-builder-for-woocommerce'),
                    $spbwc_setup_menu_title,
                    'manage_options',
                    SPBWC_PB_OPTIONS_SLUG . '/global-import',
                    array($this, 'spbwc_global_import')
                );
                // System and About sit under the Storelly menu (hidden there; reached
                // through the Settings tab bar) so WP opens that menu on them.
                add_submenu_page(
                    SPBWC_PB_OVERVIEW_SLUG,
                    esc_html__('System Infor', 'storelly-product-builder-for-woocommerce'),
                    esc_html__('System Infor', 'storelly-product-builder-for-woocommerce'),
                    'manage_options',
                    SPBWC_PB_OPTIONS_SLUG . '/system-infor',
                    array($this, 'spbwc_system_infor')
                );
                add_submenu_page(
                    SPBWC_PB_OVERVIEW_SLUG,
                    esc_html__('About', 'storelly-product-builder-for-woocommerce'),
                    esc_html__('About', 'storelly-product-builder-for-woocommerce'),
                    'manage_options',
                    SPBWC_PB_OPTIONS_SLUG . '/about',
                    array($this, 'spbwc_about')
                );
            }
        }
        public function spbwc_visual_builder() {
            // Delegate to the dedicated Visual Builder admin class loaded from
            // includes/visual-builder/. The class handles its own capability
            // check, routing (?action=list|create|edit) and view rendering.
            // Kept as a thin shim so the submenu callback registration above
            // does not need to change. If the file is somehow missing, fall
            // back to a minimal "coming soon" notice so the menu never errors.
            if ( class_exists( 'SPBWC_Visual_Builder_Admin' ) ) {
                SPBWC_Visual_Builder_Admin::render();
                return;
            }
            if ( ! current_user_can( 'spbwc_manage_product_builder' ) ) {
                wp_die( esc_html__( 'You do not have permission to access this page.', 'storelly-product-builder-for-woocommerce' ) );
            }
            ?>
            <div class="wrap">
                <h1><?php esc_html_e( 'Visual Builder', 'storelly-product-builder-for-woocommerce' ); ?></h1>
                <div class="notice notice-error inline">
                    <p>
                        <?php esc_html_e( 'Visual Builder module is not loaded. Please reinstall the plugin or contact support.', 'storelly-product-builder-for-woocommerce' ); ?>
                    </p>
                </div>
                <p>
                    <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . SPBWC_PB_BUILDER_SLUG ) ); ?>">
                        <?php esc_html_e( 'Go to Pricing Options', 'storelly-product-builder-for-woocommerce' ); ?>
                    </a>
                </p>
            </div>
            <?php
        }
        public function spbwc_create_options_table() {
            global $wpdb; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Global variable $wpdb.
            $collate = '';
            if ($wpdb->has_cap('collation')) {
                $collate = $wpdb->get_charset_collate();
            }
            require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
            if (SPBWC_PB_VERSION != get_option("spbwc_version_plugin")) {
                $tables =  "
                    CREATE TABLE {$wpdb->prefix}storelly_product_builder_options (
                    id bigint(20) unsigned NOT NULL auto_increment,
                    title text NOT NULL,
                    published  TINYINT(1) NOT NULL default 1,
                    product_ids text NULL,
                    apply_for varchar(10) NOT NULL default 'p',
                    product_cats text NULL,
                    created datetime NOT NULL default '0000-00-00 00:00:00',
                    modified datetime NOT NULL default '0000-00-00 00:00:00',
                    created_by BIGINT(20) NULL,
                    modified_by BIGINT(20) NULL,
                    fields longtext,
                    builder text NULL,
                    template_slug VARCHAR(100) NULL,
                    template_version VARCHAR(20) NULL,
                    PRIMARY KEY  (id)
                    ) $collate;
                ";
                @dbDelta($tables);
            }
        }
        public function spbwc_admin_enqueue_scripts($hook) {
            wp_register_script('spbwc-ag', SPBWC_PB_ASSETS_URL . 'libs/builderproductag.min.js', array('jquery'), '1.6.9', true);  
            wp_register_script('spbwc-snap-svg', SPBWC_PB_ASSETS_URL . 'libs/snap.svg.js', array(), '0.3.0', true);
            wp_register_script('spbwc-tiptip', SPBWC_PB_ASSETS_URL . 'js/tiptip.js', array('jquery'), SPBWC_PB_VERSION, true);
            wp_register_script('spbwc-fontfaceobserver', SPBWC_PB_ASSETS_URL . 'libs/fontfaceobserver.js', array(), '2.0.13', true);
            wp_register_script('spbwc-sweetalert-js', SPBWC_PB_ASSETS_URL . 'libs/sweetalert.min.js', array(), '5.6.10', true);
            // Depends on spbwc-dialog so notify() always reaches the token-styled
            // toast (spbwcDialog) instead of falling back to the unstyled native
            // window.alert "<site> says" popup. Declaring it as a dependency also
            // guarantees the dialog script prints before this one.
            wp_register_script('spbwc-general-js', SPBWC_PB_ASSETS_URL . 'js/storelly-general.js', array('jquery', 'spbwc-dialog'), SPBWC_PB_VERSION, true);

            // Design tokens — must load before any other Storelly admin
            // stylesheet so var(--st-*, --nbd-st-*, --gi-*) resolves.
            wp_register_style('spbwc-tokens', SPBWC_PB_CSS_URL . '_tokens.css', array(), SPBWC_PB_VERSION);

            // Shared Admin UI component library — loads on every Storelly page.
            // Contains: .spbwc-page-hero, .spbwc-block, .spbwc-cta-btn, .spbwc-input,
            // .spbwc-license-hero, .spbwc-list, .spbwc-empty-state, etc.
            wp_register_style('spbwc-admin-ui', SPBWC_PB_CSS_URL . 'storelly-admin-ui.css', array('spbwc-tokens', 'dashicons'), SPBWC_PB_VERSION);

            wp_register_style('spbwc-options-style', SPBWC_PB_CSS_URL . 'admin-options.css', array('spbwc-admin-ui', 'wp-color-picker', 'wp-jquery-ui-dialog'), filemtime( SPBWC_PB_PLUGIN_DIR . 'static/css/admin-options.css' ));
            // v2 shell for the edit-option screen — scoped under .spbwc-edit-v2,
            // does not affect the legacy list table or other screens.
            wp_register_style('spbwc-options-v2-style', SPBWC_PB_CSS_URL . 'admin-options-v2.css', array('spbwc-options-style'), filemtime( SPBWC_PB_PLUGIN_DIR . 'static/css/admin-options-v2.css' ));
            wp_register_style('spbwc-general-css', SPBWC_PB_CSS_URL . 'storelly-general.css', array('spbwc-admin-ui'), SPBWC_PB_VERSION);
            wp_register_style('spbwc-sweetalert-css', SPBWC_PB_CSS_URL . 'sweetalert.css', array(), '5.6.10');
            wp_register_style('spbwc-manager-fonts', SPBWC_PB_CSS_URL . 'manager-fonts.css', array('spbwc-admin-ui', 'spbwc-sweetalert-css'), filemtime( SPBWC_PB_PLUGIN_DIR . 'static/css/manager-fonts.css' ));
            wp_register_style('spbwc-overview-css', SPBWC_PB_CSS_URL . 'overview.css', array('spbwc-admin-ui'), SPBWC_PB_VERSION);
            wp_register_style('spbwc-license-css', SPBWC_PB_CSS_URL . 'license.css', array('spbwc-admin-ui'), SPBWC_PB_VERSION);
            wp_register_style('spbwc-products-css', SPBWC_PB_CSS_URL . 'products.css', array('spbwc-admin-ui', 'dashicons'), filemtime( SPBWC_PB_PLUGIN_DIR . 'static/css/products.css' ));

            // style menu setting
            wp_enqueue_style('spbwc-menu-setting',  SPBWC_PB_CSS_URL . '/menu-setting.css', array('spbwc-admin-ui'), SPBWC_PB_VERSION, 'all');

            // Shared Admin UI — enqueue on every Storelly admin page.
            wp_enqueue_style('spbwc-admin-ui');

            // Prevent the AngularJS flash-of-uncompiled-template (FOUC) on the
            // option/visual-builder/font editors. AngularJS (`spbwc-ag`) and the
            // app load in the FOOTER, so it only injects its own ng-cloak <style>
            // late — the body would briefly show raw `{{ }}` markup and
            // uncompiled repeaters before it bootstraps. This render-blocking
            // head rule (the app wrappers already carry `ng-cloak`) hides cloaked
            // content until Angular compiles and removes the attribute. Direction
            // agnostic, so it covers both LTR and RTL.
            wp_add_inline_style( 'spbwc-admin-ui', '[ng-cloak],[data-ng-cloak],[x-ng-cloak],.ng-cloak,.x-ng-cloak{display:none !important;}' );

            // Overview page styles — only on the top-level Overview page.
            if ( $hook === 'toplevel_page_' . SPBWC_PB_OVERVIEW_SLUG ) {
                wp_enqueue_style('spbwc-overview-css');
                // Fills in the Storelly numbers when they were not cached yet (A11).
                $spbwc_stats = class_exists( 'SPBWC_License_Manager' ) ? SPBWC_License_Manager::get_cached_overview_stats() : null;
                if ( is_wp_error( $spbwc_stats ) && 'no_cache' === $spbwc_stats->get_error_code() ) {
                    wp_enqueue_script( 'spbwc-overview-stats', SPBWC_PB_JS_URL . 'overview-stats.js', array(), SPBWC_PB_VERSION, true );
                    wp_localize_script( 'spbwc-overview-stats', 'spbwcOverviewStats', array(
                        'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
                        'nonce'    => wp_create_nonce( 'spbwc_overview_stats' ),
                        'subtitle' => __( 'Live numbers from your Storelly dashboard. Each card links straight to the related management screen.', 'storelly-product-builder-for-woocommerce' ),
                    ) );
                }
            }

            // License page styles — match hook by slug suffix (works regardless of parent slug format).
            if ( defined('SPBWC_PB_LICENSE_SLUG') && false !== strpos( $hook, SPBWC_PB_LICENSE_SLUG ) ) {
                wp_enqueue_style('spbwc-license-css');
            }

            // Products page styles.
            if ( defined('SPBWC_PB_PRODUCTS_SLUG') && false !== strpos( $hook, SPBWC_PB_PRODUCTS_SLUG ) ) {
                wp_enqueue_style('spbwc-products-css');
            }

            // Linked Product control-panel metabox — only on the WooCommerce
            // product edit/new screen. See docs/SPEC_LINKED_PRODUCT_UX.md §5.
            if ( 'post.php' === $hook || 'post-new.php' === $hook ) {
                $spbwc_screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
                if ( $spbwc_screen && isset( $spbwc_screen->post_type ) && 'product' === $spbwc_screen->post_type ) {
                    $spbwc_lp_css = SPBWC_PB_PLUGIN_DIR . 'static/css/linked-product-metabox.css';
                    $spbwc_lp_js  = SPBWC_PB_PLUGIN_DIR . 'static/js/linked-product-metabox.js';
                    wp_enqueue_style(
                        'spbwc-linked-product-metabox',
                        SPBWC_PB_CSS_URL . 'linked-product-metabox.css',
                        array( 'spbwc-admin-ui', 'dashicons' ),
                        file_exists( $spbwc_lp_css ) ? filemtime( $spbwc_lp_css ) : SPBWC_PB_VERSION
                    );
                    // SweetAlert powers the swap/unlink/shared confirms (graceful
                    // fallback to window.confirm if it fails to load).
                    if ( wp_style_is( 'spbwc-sweetalert-css', 'registered' ) ) {
                        wp_enqueue_style( 'spbwc-sweetalert-css' );
                    }
                    wp_enqueue_script(
                        'spbwc-linked-product-metabox',
                        SPBWC_PB_JS_URL . 'linked-product-metabox.js',
                        array( 'jquery', 'spbwc-sweetalert-js' ),
                        file_exists( $spbwc_lp_js ) ? filemtime( $spbwc_lp_js ) : SPBWC_PB_VERSION,
                        true
                    );
                    wp_localize_script( 'spbwc-linked-product-metabox', 'spbwcLinkedProduct', array(
                        'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                        'i18n'    => array(
                            'sharedEditTitle' => __( 'Shared option', 'storelly-product-builder-for-woocommerce' ),
                            /* translators: %d: number of other products that share this pricing option. */
                            'sharedEdit'      => __( 'This option is shared by %d other product(s). Editing its fields affects all of them. Continue?', 'storelly-product-builder-for-woocommerce' ),
                            'swapTitle'       => __( 'Swap option', 'storelly-product-builder-for-woocommerce' ),
                            'swapConfirm'     => __( 'Map this product to the selected option instead?', 'storelly-product-builder-for-woocommerce' ),
                            'unlinkTitle'     => __( 'Unlink option', 'storelly-product-builder-for-woocommerce' ),
                            'unlinkConfirm'   => __( 'Unlink this option from the product? The product builder will no longer show on this product (the option itself is not deleted).', 'storelly-product-builder-for-woocommerce' ),
                            'failed'          => __( 'Action failed. Please try again.', 'storelly-product-builder-for-woocommerce' ),
                        ),
                    ) );
                }
            }

            // Custom Quotes workspace (B2B quote redesign) — list + detail screens.
            if ( class_exists( 'SPBWC_Quote_Admin' ) && false !== strpos( $hook, SPBWC_Quote_Admin::PAGE_SLUG ) ) {
                $spbwc_quotes_css = SPBWC_PB_PLUGIN_DIR . 'static/css/quotes-admin.css';
                wp_enqueue_style( 'spbwc-quotes-admin', SPBWC_PB_CSS_URL . 'quotes-admin.css', array( 'spbwc-admin-ui' ), file_exists( $spbwc_quotes_css ) ? filemtime( $spbwc_quotes_css ) : SPBWC_PB_VERSION );
            }

            wp_localize_script('spbwc-general-js', 'storelly_admin', array(
                'url'       => admin_url('admin-ajax.php'),
                'nonce'     => wp_create_nonce( 'spbwc_download_order_designs' ),
            ));
            wp_enqueue_style('spbwc-general-css');
            wp_enqueue_script('spbwc-general-js');

            // Hook suffix is {sanitize_title( top menu title )}_page_{ submenu slug }.
            // Top menu is "Storelly Builder" → "storelly-builder_page_…".
            // We also accept the legacy "product-builder-options_page_…" form for
            // older WP versions where the menu title was different, and any hook
            // that simply ends with `_page_<builder-slug>` so the editor never
            // silently falls back to no-Angular mode again.
            $spbwc_is_builder_hook = (
                $hook === 'toplevel_page_' . SPBWC_PB_OPTIONS_SLUG
                || $hook === 'storelly-builder_page_' . SPBWC_PB_BUILDER_SLUG
                || $hook === 'product-builder-options_page_' . SPBWC_PB_BUILDER_SLUG
                || ( is_string( $hook ) && substr( $hook, - ( strlen( SPBWC_PB_BUILDER_SLUG ) + 6 ) ) === '_page_' . SPBWC_PB_BUILDER_SLUG )
            );
            if ($spbwc_is_builder_hook) {
                $spbwc_admin_options_ver = file_exists( SPBWC_PB_PLUGIN_DIR . 'static/js/admin-options.js' ) ? filemtime( SPBWC_PB_PLUGIN_DIR . 'static/js/admin-options.js' ) : SPBWC_PB_VERSION;
                wp_register_script('spbwc-options-script', SPBWC_PB_JS_URL . 'admin-options.js', array('jquery', 'wpdialogs', 'jquery-ui-resizable', 'jquery-ui-draggable', 'jquery-ui-droppable', 'jquery-ui-sortable', 'jquery-ui-datepicker', 'jquery-ui-autocomplete', 'wp-color-picker', 'spbwc-ag', 'wc-enhanced-select', 'spbwc-snap-svg', 'spbwc-tiptip'), $spbwc_admin_options_ver, true);
                wp_localize_script('spbwc-options-script', 'storelly_options', array(
                    'search_products_nonce'     => wp_create_nonce("search-products"),
                    'calendar_image'            => SPBWC_PB_ASSETS_URL . 'images/calendar.png',
                    'storelly_options_lang'    => $this->spbwc_storelly_option_i18n(),
                ));
               wp_enqueue_style('spbwc-options-style');
               wp_enqueue_style('spbwc-options-v2-style');
               wp_enqueue_script('spbwc-options-script');
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only current-page detection inside admin asset enqueue; no state change.
            $spbwc_current_page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
            if ( $hook === 'product-builder-options_page_' . SPBWC_PB_OPTIONS_SLUG . '/manager-fonts'
                 || $spbwc_current_page === SPBWC_PB_OPTIONS_SLUG . '/manager-fonts' ) {
                // CSS only — JS is registered and enqueued by spbwc_manager_fonts() page callback
                // to avoid loading manager-fonts.js twice with different handles.
                wp_enqueue_style('spbwc-manager-fonts');
            }

        }
        public function spbwc_product_builder_options() {
            if (isset($_GET['action']) && sanitize_text_field(wp_unslash($_GET['action'])) != 'copy') {
                
                $paged      = get_query_var('paged', 1);
                $ID = isset( $_REQUEST['id'] ) ? absint(wp_unslash($_REQUEST['id'])) : 0;
                $message    = array('content' => ''); 
                $current_action = sanitize_text_field(wp_unslash($_GET['action']));
                
                if (isset($_GET['message']) && sanitize_text_field(wp_unslash($_GET['message'])) == 'created') {
                    $message = array(
                        'flag'      => 'success',
                        'content'   => esc_html__('Option created successfully.', 'storelly-product-builder-for-woocommerce')
                    );
                }
                
                if ($current_action == 'unpublish') {
                    $nonce_value = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
                    if (
                        ! $nonce_value ||
                        ! wp_verify_nonce( $nonce_value, 'spbwc_unpublish_option_action' ) ||
                        ! current_user_can( 'spbwc_manage_product_builder' )
                    ) {
                        wp_die( esc_html__( 'Security check failed.', 'storelly-product-builder-for-woocommerce' ) );
                    }
                    $this->spbwc_unpublish_option($ID);
                    wp_safe_redirect(esc_url_raw(add_query_arg(array('paged' => $paged), admin_url('admin.php?page=' . SPBWC_PB_BUILDER_SLUG))));
                    exit;
                } 
                
                // v3 editor (new default per Stage B) — same load + save
                // pipeline as classic, only the view file differs. Listed
                // first so classic `edit` falls through unchanged.
                if ( $current_action == 'v3' || $current_action == 'create_v3' ) {

                    $id = ( $current_action == 'v3' && $ID > 0 ) ? $ID : 0;

                    if ( isset( $_POST['save'] ) || isset( $_POST['options'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked immediately below.
                        if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'spbwc_save_option_action' ) ) {
                            wp_die( esc_html__( 'Security check failed.', 'storelly-product-builder-for-woocommerce' ) );
                        }
                        $result = $this->spbwc_save_option( $id );
                        if ( $result['status'] ) {
                            if ( $id == 0 ) {
                                $id = $result['id'];
                                wp_safe_redirect( esc_url_raw( add_query_arg( array(
                                    'paged'   => 1,
                                    'action'  => 'v3',
                                    'id'      => $id,
                                    'message' => 'created',
                                ), admin_url( 'admin.php?page=' . SPBWC_PB_BUILDER_SLUG ) ) ) );
                                exit;
                            }
                            $message = array(
                                'flag'    => 'success',
                                'content' => esc_html__( 'Option updated.', 'storelly-product-builder-for-woocommerce' ),
                            );
                        } else {
                            $message = array( 'flag' => 'error', 'content' => '' );
                        }
                    }

                    $_options = ( $id > 0 ) ? (array) $this->spbwc_get_option( $id ) : false;
                    if ( $_options ) {
                        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Mirrors classic flow; admin-only read of data we wrote via serialize().
                        $raw_options = unserialize( $_options['fields'] );
                        if ( ! isset( $raw_options['fields'] ) ) {
                            $raw_options['fields'] = array();
                        }
                        $options             = $this->spbwc_build_options( $raw_options );
                        $options['id']       = $_options['id'];
                        $options['title']    = $_options['title'];
                        $options['published']= $_options['published'];
                        $options['created']  = $_options['created'];
                        $options['modified'] = $_options['modified'];
                        $options['product_ids'] = isset( $_options['product_ids'] ) && is_array( maybe_unserialize( $_options['product_ids'] ) )
                            ? maybe_unserialize( $_options['product_ids'] ) : array();
                        // Apply target (mode + category list) must round-trip too, or
                        // the editor reloads showing "not applied" even though the row
                        // stored an apply target — the status badge reads apply_for /
                        // product_cats, which were previously never unpacked here.
                        $options['product_cats'] = isset( $_options['product_cats'] ) && is_array( maybe_unserialize( $_options['product_cats'] ) )
                            ? maybe_unserialize( $_options['product_cats'] ) : array();
                        $options['apply_for'] = isset( $_options['apply_for'] ) && '' !== $_options['apply_for']
                            ? $_options['apply_for'] : 'p';
                    } else {
                        $options             = $this->spbwc_build_options();
                        $options['id']       = 0;
                        $options['title']    = '';
                        $options['product_ids'] = array();
                        $options['product_cats'] = array();
                        $options['apply_for']    = 'p';
                        $options['published']= 1;
                        $options['created']  = '';
                        $options['modified'] = '';
                    }

                    $default_field = $this->spbwc_default_config_field();
                    $options['spbwc_product_labels'] = array();
                    if ( ! empty( $options['product_ids'] ) && is_array( $options['product_ids'] ) ) {
                        foreach ( $options['product_ids'] as $spbwc_label_pid ) {
                            $spbwc_label_pid = absint( $spbwc_label_pid );
                            if ( $spbwc_label_pid > 0 ) {
                                $options['spbwc_product_labels'][ $spbwc_label_pid ] = get_the_title( $spbwc_label_pid );
                            }
                        }
                    }

                    // Enqueue mirrors classic dispatcher (same handle so the
                    // controller / templates run identically), plus v3-only
                    // chrome stylesheet + dirty/save helper script.
                    $spbwc_admin_options_ver = file_exists( SPBWC_PB_PLUGIN_DIR . 'static/js/admin-options.js' )
                        ? filemtime( SPBWC_PB_PLUGIN_DIR . 'static/js/admin-options.js' ) : SPBWC_PB_VERSION;
                    wp_register_script( 'spbwc_option_field_script', SPBWC_PB_JS_URL . 'admin-options.js', array( 'jquery', 'spbwc-ag' ), $spbwc_admin_options_ver, true );
                    wp_localize_script( 'spbwc_option_field_script', 'storelly_option_variable', array(
                        'STORELLY_OPTIONS'      => $options,
                        'STORELLY_OPTION_FIELD' => $default_field,
                        'ajax_url'              => esc_url( admin_url( 'admin-ajax.php' ) ),
                        'nbnonce'               => esc_attr( wp_create_nonce( 'spbwc_save_design_action' ) ),
                        'max_input_vars'        => (int) SPBWC_Storelly_PB_Util::spbwc_get_max_input_var(),
                        'preview_iframe'        => $this->spbwc_preview_iframe_data(),
                    ) );
                    wp_enqueue_script( 'spbwc_option_field_script' );
                    if ( wp_style_is( 'spbwc-options-style', 'registered' ) ) {
                        wp_enqueue_style( 'spbwc-options-style' );
                    }
                    if ( wp_style_is( 'spbwc-options-v2-style', 'registered' ) ) {
                        wp_enqueue_style( 'spbwc-options-v2-style' );
                    }
                    if ( ! wp_script_is( 'spbwc-options-script', 'enqueued' ) ) {
                        wp_localize_script( 'spbwc_option_field_script', 'storelly_options', array(
                            'search_products_nonce' => wp_create_nonce( 'search-products' ),
                            'calendar_image'        => SPBWC_PB_ASSETS_URL . 'images/calendar.png',
                            'storelly_options_lang' => $this->spbwc_storelly_option_i18n(),
                        ) );
                    }
                    wp_enqueue_media();

                    // v3-only assets (separate handles so classic edit-option
                    // is untouched).
                    $v3_css_path = SPBWC_PB_PLUGIN_DIR . 'static/css/edit-option-v3.css';
                    $v3_css_ver  = file_exists( $v3_css_path ) ? filemtime( $v3_css_path ) : SPBWC_PB_VERSION;
                    wp_enqueue_style(
                        'spbwc-edit-option-v3',
                        SPBWC_PB_CSS_URL . 'edit-option-v3.css',
                        array( 'spbwc-admin-ui', 'dashicons' ),
                        $v3_css_ver
                    );
                    $v3_js_path = SPBWC_PB_PLUGIN_DIR . 'static/js/edit-option-v3.js';
                    $v3_js_ver  = file_exists( $v3_js_path ) ? filemtime( $v3_js_path ) : SPBWC_PB_VERSION;
                    wp_enqueue_script(
                        'spbwc-edit-option-v3',
                        SPBWC_PB_JS_URL . 'edit-option-v3.js',
                        array( 'jquery', 'spbwc-ag', 'spbwc_option_field_script' ),
                        $v3_js_ver,
                        true
                    );

                    include_once SPBWC_PB_PLUGIN_DIR . 'views/options/edit-option-v3.php';
                    return;
                }

                if ($current_action == 'edit' || $current_action == 'create') {
                    
                    $id = ($current_action == 'edit' && $ID > 0) ? $ID : 0;
                    
                    if (isset($_POST['save']) || isset($_POST['options'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked immediately below.
                        // Kiểm tra Nonce (Bảo mật)
            if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash($_POST['_wpnonce']) ), 'spbwc_save_option_action' ) ) {
                            wp_die( esc_html__( 'Security check failed.', 'storelly-product-builder-for-woocommerce' ) );
                        }
                        
                        $result = $this->spbwc_save_option( $id );

                        if ($result['status']) {
                            if ( $id == 0 ) {
                                $id = $result['id'];
                            }

                            // Launched from the product metabox (spbwc_return=1 +
                            // product_id) → return to that product after saving.
                            // See docs/SPEC_LINKED_PRODUCT_UX.md §4.
                            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- POST nonce verified above; navigation hint only.
                            $spbwc_return     = isset($_GET['spbwc_return']) ? absint(wp_unslash($_GET['spbwc_return'])) : 0;
                            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- POST nonce verified above; navigation hint only.
                            $spbwc_return_pid = isset($_GET['product_id']) ? absint(wp_unslash($_GET['product_id'])) : 0;
                            if ($spbwc_return && $spbwc_return_pid) {
                                wp_safe_redirect(esc_url_raw(add_query_arg(array(
                                    'post'         => $spbwc_return_pid,
                                    'action'       => 'edit',
                                    'spbwc_notice' => 'saved',
                                ), admin_url('post.php'))));
                                exit;
                            }

                            if (isset($_GET['action']) && 'create' === sanitize_text_field(wp_unslash($_GET['action']))) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- POST nonce verified above.
                                wp_safe_redirect(esc_url_raw(add_query_arg(array(
                                    'paged'     => 1,
                                    'action'    => 'edit', // Chuyển sang action edit sau khi tạo
                                    'id'        => $id,
                                    'message'   => 'created' // Truyền thông báo
                                ), admin_url('admin.php?page=' . SPBWC_PB_BUILDER_SLUG))));
                                exit;
                            } else {
                                $message = array(
                                    'flag'      => 'success',
                                    'content'   => esc_html__('Option updated.', 'storelly-product-builder-for-woocommerce')
                                );
                            }
                        } else {
                            $message = array(
                                'flag'      => 'error',
                                'content'   => ''
                            );
                        }
                    }
                    
                    $_options = ($id > 0) ? (array) $this->spbwc_get_option($id) : false;
                    
                    if ($_options) {
                        $raw_options = unserialize($_options['fields']);
                        if (!isset($raw_options["fields"])) {
                            $raw_options["fields"] = array();
                        }
                        $options                        = $this->spbwc_build_options($raw_options);
                        $options['id']                  = $_options['id'];
                        $options['title']               = $_options['title'];
                        $options['published']           = $_options['published'];
                        $options['created']             = $_options['created'];
                        $options['modified']            = $_options['modified'];
                        $options['product_ids']         = isset($_options['product_ids']) ? (is_array(maybe_unserialize($_options['product_ids'])) ? maybe_unserialize($_options['product_ids']) : array()) : array();
                        // Round-trip the apply target (see v3 loader above) so the
                        // "applied to N products / categories" status reflects the
                        // saved row instead of always defaulting to an empty product list.
                        $options['product_cats']        = isset($_options['product_cats']) ? (is_array(maybe_unserialize($_options['product_cats'])) ? maybe_unserialize($_options['product_cats']) : array()) : array();
                        $options['apply_for']           = isset($_options['apply_for']) && '' !== $_options['apply_for'] ? $_options['apply_for'] : 'p';
                    } else {
                        $options = $this->spbwc_build_options();
                        $options['id']                  = 0;
                        $options['title']               = '';
                        $options['product_ids']         = array();
                        $options['product_cats']        = array();
                        $options['apply_for']           = 'p';
                        $options['published']           = 1;
                        $options['created']             = '';
                        $options['modified']            = '';
                    }
                    
                    $default_field = $this->spbwc_default_config_field();
                    $product_id = (isset($_GET['product_id']) && absint(wp_unslash($_GET['product_id'])) > 0) ? absint(wp_unslash($_GET['product_id'])) : 0;
                    if ($product_id) {
                        if (!$_options) {
                            $options['product_ids'] = array(0 => $product_id);
                        }
                    }
                    // Product id -> name map so the media picker title can show which
                    // product's images the merchant is browsing.
                    $options['spbwc_product_labels'] = array();
                    if (!empty($options['product_ids']) && is_array($options['product_ids'])) {
                        foreach ($options['product_ids'] as $spbwc_label_pid) {
                            $spbwc_label_pid = absint($spbwc_label_pid);
                            if ($spbwc_label_pid > 0) {
                                $options['spbwc_product_labels'][$spbwc_label_pid] = get_the_title($spbwc_label_pid);
                            }
                        }
                    }

                    // Must depend on Angular ('spbwc-ag') so {{ }} interpolation
                    // and ng-controller="optionCtrl" inside edit-option.php bind
                    // even when the global admin_enqueue_scripts hook check
                    // misses (e.g. when the parent menu title changes and the
                    // hook suffix no longer matches the legacy form).
                    $spbwc_admin_options_ver = file_exists( SPBWC_PB_PLUGIN_DIR . 'static/js/admin-options.js' ) ? filemtime( SPBWC_PB_PLUGIN_DIR . 'static/js/admin-options.js' ) : SPBWC_PB_VERSION;
                    wp_register_script('spbwc_option_field_script', SPBWC_PB_JS_URL . 'admin-options.js', array('jquery', 'spbwc-ag'), $spbwc_admin_options_ver, true);
                    wp_localize_script('spbwc_option_field_script', 'storelly_option_variable', array(
                        'STORELLY_OPTIONS' =>  $options,
                        'STORELLY_OPTION_FIELD' => $default_field,
                        'ajax_url' => esc_url(admin_url('admin-ajax.php')),
                        'nbnonce' => esc_attr(wp_create_nonce('spbwc_save_design_action')),
                        'max_input_vars' => (int) SPBWC_Storelly_PB_Util::spbwc_get_max_input_var(),
                        'preview_iframe' => $this->spbwc_preview_iframe_data(),
                    ));
                    wp_enqueue_script("spbwc_option_field_script");
                    // Defensive enqueue — guarantees admin-options + v2 shell
                    // styles render even if the global hook check at
                    // admin_enqueue_scripts didn't fire for this hook suffix.
                    if ( wp_style_is( 'spbwc-options-style', 'registered' ) ) {
                        wp_enqueue_style( 'spbwc-options-style' );
                    }
                    if ( wp_style_is( 'spbwc-options-v2-style', 'registered' ) ) {
                        wp_enqueue_style( 'spbwc-options-v2-style' );
                    }
                    // Also localize the `storelly_options` bag for legacy
                    // i18n strings used by admin-options.js (used by
                    // add_field -> field.general.title.value etc.).
                    if ( ! wp_script_is( 'spbwc-options-script', 'enqueued' ) ) {
                        wp_localize_script( 'spbwc_option_field_script', 'storelly_options', array(
                            'search_products_nonce' => wp_create_nonce( 'search-products' ),
                            'calendar_image'        => SPBWC_PB_ASSETS_URL . 'images/calendar.png',
                            'storelly_options_lang' => $this->spbwc_storelly_option_i18n(),
                        ) );
                    }
                    // Breadcrumb + return chrome when launched from a product
                    // metabox. See docs/SPEC_LINKED_PRODUCT_UX.md §4.
                    if ( $product_id ) {
                        $spbwc_bc_back  = esc_url( add_query_arg( array( 'post' => $product_id, 'action' => 'edit' ), admin_url( 'post.php' ) ) );
                        $spbwc_bc_list  = esc_url( admin_url( 'admin.php?page=' . SPBWC_PB_PRODUCTS_SLUG ) );
                        $spbwc_bc_title = get_the_title( $product_id );
                        echo '<nav class="spbwc-lp-breadcrumb" aria-label="' . esc_attr__( 'Breadcrumb', 'storelly-product-builder-for-woocommerce' ) . '">';
                        echo '<a href="' . esc_url( $spbwc_bc_list ) . '">' . esc_html__( 'Linked Products', 'storelly-product-builder-for-woocommerce' ) . '</a>';
                        echo '<span class="spbwc-lp-breadcrumb__sep" aria-hidden="true">&rsaquo;</span>';
                        echo '<a href="' . esc_url( $spbwc_bc_back ) . '">' . esc_html( $spbwc_bc_title ) . '</a>'; // nosemgrep: echoed-request -- escaped with esc_url()
                        echo '<span class="spbwc-lp-breadcrumb__sep" aria-hidden="true">&rsaquo;</span>';
                        echo '<span class="spbwc-lp-breadcrumb__current">' . ( $id > 0
                            ? esc_html( sprintf( /* translators: %d: option id */ esc_html__( 'Option #%d', 'storelly-product-builder-for-woocommerce' ), $id ) )
                            : esc_html__( 'New option', 'storelly-product-builder-for-woocommerce' ) ) . '</span>';
                        echo '<a class="spbwc-lp-breadcrumb__back" href="' . esc_url( $spbwc_bc_back ) . '"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>' . esc_html__( 'Back to product', 'storelly-product-builder-for-woocommerce' ) . '</a>'; // nosemgrep: echoed-request -- escaped with esc_url()
                        echo '</nav>';
                    }
                    include_once(SPBWC_PB_PLUGIN_DIR . 'views/options/edit-option.php');
                }
            } else {
                require_once SPBWC_PB_PLUGIN_DIR . 'includes/options/fields-list-table.php';
                $spbwc_options = new SPBWC_Storelly_Options_List_Table();
                include_once(SPBWC_PB_PLUGIN_DIR . 'views/options/options-list-table.php');
            }
        }
        /**
         * Context the edit-option "Preview as storefront" iframe needs: the
         * gated preview endpoint URL (nonce baked in), the expected postMessage
         * origin, and the shop currency symbol. Returns an empty array when the
         * shared renderer isn't loaded so the JS can hide the affordance.
         *
         * @return array
         */
        private function spbwc_preview_iframe_data() {
            if ( ! class_exists( 'SPBWC_Template_Preview_Render' ) ) {
                return array();
            }
            $home   = home_url( '/' );
            $origin = wp_parse_url( $home, PHP_URL_SCHEME ) . '://' . wp_parse_url( $home, PHP_URL_HOST );
            $port   = wp_parse_url( $home, PHP_URL_PORT );
            if ( $port ) {
                $origin .= ':' . $port;
            }
            return array(
                'url'      => SPBWC_Template_Preview_Render::preview_url(),
                'origin'   => $origin,
                'currency' => function_exists( 'get_woocommerce_currency_symbol' )
                    ? html_entity_decode( (string) get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' )
                    : '$',
            );
        }

        public function spbwc_products_manager() {
            if ( ! current_user_can( 'spbwc_manage_product_builder' ) ) {
                wp_die( esc_html__( 'You do not have permission to access this page.', 'storelly-product-builder-for-woocommerce' ) );
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only listing filters.
            $search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination value.
            $paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
            $filter = isset( $_GET['filter'] ) ? sanitize_key( wp_unslash( $_GET['filter'] ) ) : 'all';
            if ( ! in_array( $filter, array( 'all', 'mapped', 'unmapped' ), true ) ) {
                $filter = 'all';
            }

            $per_page = 20;

            // Collect product IDs with a mapped printing option for filter tabs + counts.
            $spbwc_mapped_ids = $this->spbwc_get_mapped_product_ids();

            // Count totals for filter tabs (no_found_rows=false needed for found_posts).
            $spbwc_count_query = new WP_Query( array(
                'post_type'      => 'product',
                'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
                'posts_per_page' => -1,
                's'              => $search,
                'fields'         => 'ids',
                'no_found_rows'  => false,
            ) );
            $count_all = (int) $spbwc_count_query->found_posts;

            if ( ! empty( $spbwc_mapped_ids ) ) {
                $spbwc_mapped_count_query = new WP_Query( array(
                    'post_type'      => 'product',
                    'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
                    'posts_per_page' => -1,
                    's'              => $search,
                    'post__in'       => $spbwc_mapped_ids,
                    'fields'         => 'ids',
                    'no_found_rows'  => false,
                ) );
                $count_mapped   = (int) $spbwc_mapped_count_query->found_posts;
                $count_unmapped = $count_all - $count_mapped;
            } else {
                $count_mapped   = 0;
                $count_unmapped = $count_all;
            }

            // Main query — server-side option filter applied.
            $spbwc_main_args = array(
                'post_type'      => 'product',
                'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
                'posts_per_page' => $per_page,
                'paged'          => $paged,
                's'              => $search,
                'orderby'        => 'date',
                'order'          => 'DESC',
            );
            if ( 'mapped' === $filter && ! empty( $spbwc_mapped_ids ) ) {
                $spbwc_main_args['post__in'] = $spbwc_mapped_ids;
            } elseif ( 'unmapped' === $filter && ! empty( $spbwc_mapped_ids ) ) {
                // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Admin-only filter; mapped-id set is small and bounded.
                $spbwc_main_args['post__not_in'] = $spbwc_mapped_ids;
            }
            $products_query = new WP_Query( $spbwc_main_args );

            // Pre-fetch option ID + field count for each product on the current page.
            $spbwc_product_data = array();
            if ( $products_query->have_posts() ) {
                while ( $products_query->have_posts() ) {
                    $products_query->the_post();
                    $spbwc_pid    = get_the_ID();
                    $spbwc_opt_id = $this->spbwc_get_product_option( $spbwc_pid );
                    $spbwc_fc     = 0;
                    if ( $spbwc_opt_id ) {
                        $spbwc_opt_row = $this->spbwc_get_option( $spbwc_opt_id );
                        if ( ! empty( $spbwc_opt_row['fields'] ) ) {
                            $spbwc_raw = maybe_unserialize( $spbwc_opt_row['fields'] );
                            $spbwc_fc  = ( is_array( $spbwc_raw ) && isset( $spbwc_raw['fields'] ) )
                                ? count( $spbwc_raw['fields'] )
                                : 0;
                        }
                    }
                    $spbwc_product_data[ $spbwc_pid ] = array(
                        'option_id'   => $spbwc_opt_id,
                        'field_count' => $spbwc_fc,
                        'is_mapped'   => ! empty( $spbwc_opt_id ),
                    );
                }
                $products_query->rewind_posts();
                wp_reset_postdata();
            }

            $product_categories = get_terms( array(
                'taxonomy'   => 'product_cat',
                'hide_empty' => false,
                'orderby'    => 'name',
                'order'      => 'ASC',
            ) );
            if ( is_wp_error( $product_categories ) ) {
                $product_categories = array();
            }

            include_once SPBWC_PB_PLUGIN_DIR . 'views/products.php';
        }

        public function spbwc_load_products() {
            check_ajax_referer( 'spbwc_load_products_nonce', 'nonce' );

            if ( ! current_user_can( 'spbwc_manage_product_builder' ) ) {
                wp_send_json_error( __( 'Permission denied.', 'storelly-product-builder-for-woocommerce' ) );
            }

            $paged         = isset( $_POST['paged'] ) ? max( 1, absint( wp_unslash( $_POST['paged'] ) ) ) : 1;
            $search        = isset( $_POST['s'] ) ? sanitize_text_field( wp_unslash( $_POST['s'] ) ) : '';
            $option_filter = isset( $_POST['option_filter'] ) ? sanitize_key( wp_unslash( $_POST['option_filter'] ) ) : 'all';
            if ( ! in_array( $option_filter, array( 'all', 'mapped', 'unmapped' ), true ) ) {
                $option_filter = 'all';
            }
            $ps_filter    = isset( $_POST['post_status_filter'] ) ? sanitize_key( wp_unslash( $_POST['post_status_filter'] ) ) : '';
            $product_type = isset( $_POST['product_type'] ) ? sanitize_key( wp_unslash( $_POST['product_type'] ) ) : '';
            $product_cat  = isset( $_POST['product_cat'] ) ? absint( wp_unslash( $_POST['product_cat'] ) ) : 0;
            $stock_status = isset( $_POST['stock_status'] ) ? sanitize_key( wp_unslash( $_POST['stock_status'] ) ) : '';
            $per_page     = 20;

            $valid_statuses  = array( 'publish', 'draft', 'pending', 'private' );
            $post_status_arg = ( in_array( $ps_filter, $valid_statuses, true ) )
                ? array( $ps_filter )
                : array( 'publish', 'draft', 'pending', 'private' );

            // Build shared taxonomy + meta query args.
            $tax_query  = array();
            $meta_query = array();
            if ( ! empty( $product_type ) ) {
                $tax_query[] = array( 'taxonomy' => 'product_type', 'field' => 'slug', 'terms' => $product_type );
            }
            if ( $product_cat > 0 ) {
                $tax_query[] = array( 'taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => $product_cat );
            }
            if ( count( $tax_query ) > 1 ) {
                array_unshift( $tax_query, array( 'relation' => 'AND' ) );
            }
            if ( ! empty( $stock_status ) ) {
                $meta_query[] = array( 'key' => '_stock_status', 'value' => $stock_status, 'compare' => '=' );
            }

            $shared = array(
                'post_type'   => 'product',
                'post_status' => $post_status_arg,
                's'           => $search,
            );
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Admin product-list filter; necessary to scope by taxonomy.
            if ( ! empty( $tax_query ) )  { $shared['tax_query']  = $tax_query; }
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin product-list filter; necessary to scope by stock meta.
            if ( ! empty( $meta_query ) ) { $shared['meta_query'] = $meta_query; }

            // Tab counts (reflect current search + extra filters, but not option_filter).
            $spbwc_mapped_ids = $this->spbwc_get_mapped_product_ids();

            $count_q  = new WP_Query( array_merge( $shared, array( 'posts_per_page' => -1, 'fields' => 'ids', 'no_found_rows' => false ) ) );
            $count_all = (int) $count_q->found_posts;
            if ( ! empty( $spbwc_mapped_ids ) ) {
                $mapped_q     = new WP_Query( array_merge( $shared, array( 'posts_per_page' => -1, 'fields' => 'ids', 'no_found_rows' => false, 'post__in' => $spbwc_mapped_ids ) ) );
                $count_mapped = (int) $mapped_q->found_posts;
            } else {
                $count_mapped = 0;
            }
            $count_unmapped = $count_all - $count_mapped;

            // Main paginated query.
            $main_args = array_merge( $shared, array(
                'posts_per_page' => $per_page,
                'paged'          => $paged,
                'orderby'        => 'date',
                'order'          => 'DESC',
            ) );
            if ( 'mapped' === $option_filter && ! empty( $spbwc_mapped_ids ) ) {
                $main_args['post__in'] = $spbwc_mapped_ids;
            } elseif ( 'unmapped' === $option_filter && ! empty( $spbwc_mapped_ids ) ) {
                // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Admin-only filter; mapped-id set is small and bounded.
                $main_args['post__not_in'] = $spbwc_mapped_ids;
            }
            $products_query = new WP_Query( $main_args );

            // Pre-fetch option ID + field count.
            $spbwc_product_data = array();
            if ( $products_query->have_posts() ) {
                while ( $products_query->have_posts() ) {
                    $products_query->the_post();
                    $spbwc_pid    = get_the_ID();
                    $spbwc_opt_id = $this->spbwc_get_product_option( $spbwc_pid );
                    $spbwc_fc     = 0;
                    if ( $spbwc_opt_id ) {
                        $spbwc_opt_row = $this->spbwc_get_option( $spbwc_opt_id );
                        if ( ! empty( $spbwc_opt_row['fields'] ) ) {
                            $spbwc_raw = maybe_unserialize( $spbwc_opt_row['fields'] );
                            $spbwc_fc  = ( is_array( $spbwc_raw ) && isset( $spbwc_raw['fields'] ) )
                                ? count( $spbwc_raw['fields'] ) : 0;
                        }
                    }
                    $spbwc_product_data[ $spbwc_pid ] = array(
                        'option_id'   => $spbwc_opt_id,
                        'field_count' => $spbwc_fc,
                        'is_mapped'   => ! empty( $spbwc_opt_id ),
                    );
                }
                $products_query->rewind_posts();
                wp_reset_postdata();
            }

            // Buffer card HTML.
            ob_start();
            if ( $products_query->have_posts() ) {
                include SPBWC_PB_PLUGIN_DIR . 'views/_products-cards.php';
            } else {
                ?>
                <div class="spbwc-products-ajax-empty">
                    <div class="spbwc-empty-state">
                        <div class="spbwc-empty-state__icon"><span class="dashicons dashicons-products" aria-hidden="true"></span></div>
                        <h3 class="spbwc-empty-state__title"><?php esc_html_e( 'No products found', 'storelly-product-builder-for-woocommerce' ); ?></h3>
                        <p class="spbwc-empty-state__text"><?php esc_html_e( 'Try adjusting your search or filters.', 'storelly-product-builder-for-woocommerce' ); ?></p>
                    </div>
                </div>
                <?php
            }
            $cards_html = ob_get_clean();

            // Pagination HTML.
            $total_pages     = (int) $products_query->max_num_pages;
            $found_posts     = (int) $products_query->found_posts;
            $pagination_html = '';
            if ( $total_pages > 1 ) {
                $pagination_html = paginate_links( array(
                    'base'      => add_query_arg( array( 'page' => SPBWC_PB_PRODUCTS_SLUG, 's' => $search, 'paged' => '%#%' ), admin_url( 'admin.php' ) ),
                    'format'    => '',
                    'prev_text' => '&laquo;',
                    'next_text' => '&raquo;',
                    'total'     => $total_pages,
                    'current'   => $paged,
                    'type'      => 'plain',
                ) );
            }

            $from         = $found_posts > 0 ? ( ( $paged - 1 ) * $per_page ) + 1 : 0;
            $to           = $found_posts > 0 ? min( $paged * $per_page, $found_posts ) : 0;
            $summary_html = $found_posts > 0
                ? sprintf(
                    /* translators: 1: from, 2: to, 3: total */
                    __( 'Showing %1$s–%2$s of %3$s products', 'storelly-product-builder-for-woocommerce' ),
                    '<strong>' . absint( $from ) . '</strong>',
                    '<strong>' . absint( $to ) . '</strong>',
                    '<strong>' . absint( $found_posts ) . '</strong>'
                )
                : '';

            wp_send_json_success( array(
                'cards_html'      => $cards_html,
                'pagination_html' => $pagination_html,
                'summary_html'    => $summary_html,
                'count_all'       => $count_all,
                'count_mapped'    => $count_mapped,
                'count_unmapped'  => $count_unmapped,
                'option_filter'   => $option_filter,
                'found_posts'     => $found_posts,
                'total_pages'     => $total_pages,
                'current_page'    => $paged,
                'from'            => $from,
                'to'              => $to,
            ) );
        }


        public function spbwc_quotes_manager() {
            if ( ! current_user_can( 'spbwc_manage_product_builder' ) ) {
                wp_die( esc_html__( 'You do not have permission to access this page.', 'storelly-product-builder-for-woocommerce' ) );
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab/search query args.
            $tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'get-quote';
            if ( ! in_array( $tab, array( 'get-quote', 'form-builder', 'import' ), true ) ) {
                $tab = 'get-quote';
            }

            if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['spbwc_save_quote_settings'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked below.
                check_admin_referer( 'spbwc_quote_settings_action', 'spbwc_quote_settings_nonce' );
                $posted_mode = isset( $_POST['display_mode'] ) ? sanitize_key( wp_unslash( $_POST['display_mode'] ) ) : 'both'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
                if ( ! in_array( $posted_mode, array( 'both', 'replace', 'quote_only' ), true ) ) {
                    $posted_mode = 'both';
                }
                $posted_pos = isset( $_POST['quote_badge_position'] ) ? sanitize_key( wp_unslash( $_POST['quote_badge_position'] ) ) : 'bottom-right'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
                if ( ! in_array( $posted_pos, array( 'bottom-right', 'bottom-left', 'top-right', 'top-left' ), true ) ) {
                    $posted_pos = 'bottom-right';
                }
                $posted_quote_mode = isset( $_POST['quote_mode'] ) ? sanitize_key( wp_unslash( $_POST['quote_mode'] ) ) : 'single'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
                if ( ! in_array( $posted_quote_mode, array( 'single', 'cart' ), true ) ) {
                    $posted_quote_mode = 'single';
                }
                $settings = array(
                    'enable_quote'      => isset( $_POST['enable_quote'] ) ? sanitize_text_field( wp_unslash( $_POST['enable_quote'] ) ) : 'no', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
                    'admin_email'       => isset( $_POST['admin_email'] ) ? sanitize_email( wp_unslash( $_POST['admin_email'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
                    'success_message'   => isset( $_POST['success_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['success_message'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
                    'display_mode'      => $posted_mode,
                    // Quote request flow (QF5): single-product modal vs multi-product quote cart.
                    'quote_mode'        => $posted_quote_mode,
                    'enable_quote_page' => isset( $_POST['enable_quote_page'] ) ? 'yes' : 'no', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
                    'terms_url'         => isset( $_POST['terms_url'] ) ? esc_url_raw( wp_unslash( $_POST['terms_url'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
                    // Site-wide floating "Request a Quote" badge (M6).
                    'enable_quote_badge'   => isset( $_POST['enable_quote_badge'] ) ? 'yes' : 'no', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
                    'quote_badge_position' => $posted_pos,
                    'quote_badge_label'    => isset( $_POST['quote_badge_label'] ) ? sanitize_text_field( wp_unslash( $_POST['quote_badge_label'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
                    'quote_badge_url'      => isset( $_POST['quote_badge_url'] ) ? esc_url_raw( wp_unslash( $_POST['quote_badge_url'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
                );
                update_option( 'spbwc_quote_settings', $settings );
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Quote settings saved.', 'storelly-product-builder-for-woocommerce' ) . '</p></div>';
            }
            if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['spbwc_save_quote_form'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked below.
                check_admin_referer( 'spbwc_quote_form_action', 'spbwc_quote_form_nonce' );
                $fields = $this->spbwc_get_default_quote_form_fields();
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; each element sanitized via sanitize_key/sanitize_text_field in the loop below.
                $posted_names = isset( $_POST['field_name'] ) ? (array) wp_unslash( $_POST['field_name'] ) : array();
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; each element sanitized via sanitize_key in the loop below.
                $posted_types = isset( $_POST['field_type'] ) ? (array) wp_unslash( $_POST['field_type'] ) : array();
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; each element sanitized via sanitize_text_field in the loop below.
                $posted_labels = isset( $_POST['field_label'] ) ? (array) wp_unslash( $_POST['field_label'] ) : array();
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; each element sanitized via sanitize_text_field in the loop below.
                $posted_placeholders = isset( $_POST['field_placeholder'] ) ? (array) wp_unslash( $_POST['field_placeholder'] ) : array();
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; each element sanitized via sanitize_key in the loop below.
                $posted_validation = isset( $_POST['field_validation'] ) ? (array) wp_unslash( $_POST['field_validation'] ) : array();
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; values compared as string indices via in_array() only.
                $posted_required = isset( $_POST['field_required'] ) ? (array) wp_unslash( $_POST['field_required'] ) : array();
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; values compared as string indices via in_array() only.
                $posted_enabled = isset( $_POST['field_enabled'] ) ? (array) wp_unslash( $_POST['field_enabled'] ) : array();
                // File-field config (parallel-indexed text/number inputs always submit; allow_multiple is presence-based by index like required/enabled).
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; sanitized in the loop below.
                $posted_allow_type = isset( $_POST['field_allow_type'] ) ? (array) wp_unslash( $_POST['field_allow_type'] ) : array();
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; cast to float/int in the loop below.
                $posted_max_size = isset( $_POST['field_max_size'] ) ? (array) wp_unslash( $_POST['field_max_size'] ) : array();
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; cast to int in the loop below.
                $posted_max_files = isset( $_POST['field_max_files'] ) ? (array) wp_unslash( $_POST['field_max_files'] ) : array();
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; values compared as string indices via in_array() only.
                $posted_allow_multiple = isset( $_POST['field_allow_multiple'] ) ? (array) wp_unslash( $_POST['field_allow_multiple'] ) : array();
                // Choices of a select field, one per line (textareas always submit, so the index lines up).
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; sanitized line by line in the loop below.
                $posted_options = isset( $_POST['field_options'] ) ? (array) wp_unslash( $_POST['field_options'] ) : array();
                $rows = max(
                    count( $posted_names ),
                    count( $posted_types ),
                    count( $posted_labels ),
                    count( $posted_placeholders ),
                    count( $posted_validation )
                );
                $new_fields = array();
                for ( $i = 0; $i < $rows; $i++ ) {
                    $name = isset( $posted_names[ $i ] ) ? sanitize_key( $posted_names[ $i ] ) : '';
                    if ( '' === $name ) {
                        continue;
                    }
                    $type = isset( $posted_types[ $i ] ) ? sanitize_key( $posted_types[ $i ] ) : 'text';
                    if ( ! in_array( $type, array( 'text', 'email', 'textarea', 'tel', 'select', 'file' ), true ) ) {
                        $type = 'text';
                    }
                    $field = array(
                        'name'        => $name,
                        'type'        => $type,
                        'label'       => isset( $posted_labels[ $i ] ) ? sanitize_text_field( $posted_labels[ $i ] ) : ucfirst( $name ),
                        'placeholder' => isset( $posted_placeholders[ $i ] ) ? sanitize_text_field( $posted_placeholders[ $i ] ) : '',
                        'validation'  => isset( $posted_validation[ $i ] ) ? sanitize_key( $posted_validation[ $i ] ) : '',
                        'required'    => in_array( (string) $i, $posted_required, true ) ? '1' : '0',
                        'enabled'     => in_array( (string) $i, $posted_enabled, true ) ? '1' : '0',
                    );
                    if ( 'file' === $type ) {
                        // Normalize the comma list to lowercase a-z0-9 extensions.
                        $raw_exts = isset( $posted_allow_type[ $i ] ) ? sanitize_text_field( $posted_allow_type[ $i ] ) : '';
                        $exts     = array_filter( array_map(
                            static function ( $e ) {
                                return preg_replace( '/[^a-z0-9]/', '', strtolower( trim( $e ) ) );
                            },
                            explode( ',', $raw_exts )
                        ) );
                        $field['allow_multiple'] = in_array( (string) $i, $posted_allow_multiple, true ) ? '1' : '0';
                        $field['max_files']      = isset( $posted_max_files[ $i ] ) ? max( 1, absint( $posted_max_files[ $i ] ) ) : 5;
                        $field['max_size']       = isset( $posted_max_size[ $i ] ) ? max( 0, (float) $posted_max_size[ $i ] ) : 0;
                        $field['allow_type']     = implode( ',', array_unique( $exts ) );
                    }
                    if ( 'select' === $type ) {
                        $choices = array();
                        foreach ( preg_split( '/\r\n|\r|\n/', isset( $posted_options[ $i ] ) ? (string) $posted_options[ $i ] : '' ) as $line ) {
                            $line = sanitize_text_field( $line );
                            if ( '' !== $line ) {
                                $choices[ $line ] = $line;
                            }
                        }
                        $field['options'] = implode( "\n", array_slice( array_values( $choices ), 0, 100 ) );
                    }
                    $new_fields[ $name ] = $field;
                }
                if ( ! empty( $new_fields ) ) {
                    $fields = $new_fields;
                }
                update_option( 'spbwc_quote_form_fields', $fields );
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Quote form fields saved.', 'storelly-product-builder-for-woocommerce' ) . '</p></div>';
            }

            $settings = get_option( 'spbwc_quote_settings', array() );
            $enable_quote = isset( $settings['enable_quote'] ) ? $settings['enable_quote'] : 'no';
            $admin_email = isset( $settings['admin_email'] ) ? $settings['admin_email'] : get_option( 'admin_email' );
            $success_message = isset( $settings['success_message'] ) ? $settings['success_message'] : __( 'Your quote request has been sent successfully.', 'storelly-product-builder-for-woocommerce' );
            $display_mode = isset( $settings['display_mode'] ) ? $settings['display_mode'] : 'both';
            $quote_mode   = ( isset( $settings['quote_mode'] ) && 'cart' === $settings['quote_mode'] ) ? 'cart' : 'single';
            $enable_quote_page = isset( $settings['enable_quote_page'] ) ? $settings['enable_quote_page'] : 'no';
            $terms_url    = isset( $settings['terms_url'] ) ? $settings['terms_url'] : '';
            $enable_quote_badge   = isset( $settings['enable_quote_badge'] ) ? $settings['enable_quote_badge'] : 'yes';
            $quote_badge_position = isset( $settings['quote_badge_position'] ) ? $settings['quote_badge_position'] : 'bottom-right';
            $quote_badge_label    = ( isset( $settings['quote_badge_label'] ) && '' !== $settings['quote_badge_label'] ) ? $settings['quote_badge_label'] : __( 'Request a Quote', 'storelly-product-builder-for-woocommerce' );
            $quote_badge_url      = isset( $settings['quote_badge_url'] ) ? $settings['quote_badge_url'] : '';
            $form_fields = get_option( 'spbwc_quote_form_fields', $this->spbwc_get_default_quote_form_fields() );
            ?>
            <div class="wrap spbwc-settings-wrap">
                <header class="spbwc-page-hero">
                    <div class="spbwc-page-hero__grid">
                        <div class="spbwc-page-hero__body">
                            <div class="spbwc-page-hero__eyebrow">
                                <span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span>
                                <?php esc_html_e( 'Storelly Product Builder', 'storelly-product-builder-for-woocommerce' ); ?>
                            </div>
                            <h1 class="spbwc-page-hero__title">
                                <span class="dashicons dashicons-admin-settings" aria-hidden="true"></span>
                                <?php esc_html_e( 'Quote Settings', 'storelly-product-builder-for-woocommerce' ); ?>
                            </h1>
                            <p class="spbwc-page-hero__subtitle">
                                <?php
                                printf(
                                    /* translators: %s: link to the Quotes workspace */
                                    esc_html__( 'Enable Get Quote and build the request form. Submitted quotes live under %s.', 'storelly-product-builder-for-woocommerce' ),
                                    '<a href="' . esc_url( admin_url( 'admin.php?page=storelly-product-builder-for-woocommerce-custom-quotes' ) ) . '" style="color:#fff;text-decoration:underline;">' . esc_html__( 'Quotes', 'storelly-product-builder-for-woocommerce' ) . '</a>'
                                );
                                ?>
                            </p>
                        </div>
                    </div>
                </header>
                <?php // Anchor so WP admin notices land below the hero, not on it. ?>
                <hr class="wp-header-end" />

                <!-- Tab navigation — switching is JS-powered (no reload) -->
                <h2 class="nav-tab-wrapper spbwc-settings-tabs" id="spbwc-quotes-nav">
                    <a href="<?php echo esc_url( add_query_arg( array( 'page' => SPBWC_PB_QUOTES_SLUG, 'tab' => 'get-quote' ), admin_url( 'admin.php' ) ) ); ?>"
                       data-tab="get-quote" class="nav-tab <?php echo ( 'get-quote' === $tab ) ? 'nav-tab-active' : ''; ?>">
                        <span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
                        <?php esc_html_e( 'Get Quote', 'storelly-product-builder-for-woocommerce' ); ?>
                    </a>
                    <a href="<?php echo esc_url( add_query_arg( array( 'page' => SPBWC_PB_QUOTES_SLUG, 'tab' => 'form-builder' ), admin_url( 'admin.php' ) ) ); ?>"
                       data-tab="form-builder" class="nav-tab <?php echo ( 'form-builder' === $tab ) ? 'nav-tab-active' : ''; ?>">
                        <span class="dashicons dashicons-feedback" aria-hidden="true"></span>
                        <?php esc_html_e( 'Form Builder', 'storelly-product-builder-for-woocommerce' ); ?>
                    </a>
                    <?php if ( class_exists( 'SPBWC_Quote_Import' ) ) : ?>
                    <a href="<?php echo esc_url( add_query_arg( array( 'page' => SPBWC_PB_QUOTES_SLUG, 'tab' => 'import' ), admin_url( 'admin.php' ) ) ); ?>"
                       data-tab="import" class="nav-tab <?php echo ( 'import' === $tab ) ? 'nav-tab-active' : ''; ?>">
                        <span class="dashicons dashicons-download" aria-hidden="true"></span>
                        <?php esc_html_e( 'Import', 'storelly-product-builder-for-woocommerce' ); ?>
                    </a>
                    <?php endif; ?>
                </h2>
                    <!-- ── Get Quote Settings ──────────────────────────── -->
                    <div class="spbwc-quotes-panel" data-panel="get-quote"<?php echo ( 'get-quote' !== $tab ) ? ' style="display:none;"' : ''; ?>>
                    <div class="spbwc-block">
                        <div class="spbwc-block__head">
                            <h3 class="spbwc-block__title">
                                <span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
                                <?php esc_html_e( 'Get Quote Settings', 'storelly-product-builder-for-woocommerce' ); ?>
                            </h3>
                        </div>
                        <form method="post">
                            <?php wp_nonce_field( 'spbwc_quote_settings_action', 'spbwc_quote_settings_nonce' ); ?>
                            <div class="spbwc-setting-rows">
                                <!-- Enable Get Quote -->
                                <div class="spbwc-setting-row">
                                    <div class="spbwc-setting-row__label">
                                        <?php esc_html_e( 'Enable Get Quote', 'storelly-product-builder-for-woocommerce' ); ?>
                                    </div>
                                    <div class="spbwc-setting-row__control">
                                        <div class="spbwc-radio-group">
                                            <label class="spbwc-radio-group__option">
                                                <input type="radio" name="enable_quote" value="yes" <?php checked( $enable_quote, 'yes' ); ?> />
                                                <span class="spbwc-radio-group__lbl"><?php esc_html_e( 'Yes', 'storelly-product-builder-for-woocommerce' ); ?></span>
                                            </label>
                                            <label class="spbwc-radio-group__option">
                                                <input type="radio" name="enable_quote" value="no" <?php checked( $enable_quote, 'no' ); ?> />
                                                <span class="spbwc-radio-group__lbl"><?php esc_html_e( 'No', 'storelly-product-builder-for-woocommerce' ); ?></span>
                                            </label>
                                        </div>
                                    </div>
                                    <p class="spbwc-setting-row__hint"><?php esc_html_e( 'Allow customers to request a quote instead of buying directly. When enabled, a "Get Quote" button appears on product pages.', 'storelly-product-builder-for-woocommerce' ); ?></p>
                                </div>
                                <!-- Notification Email -->
                                <div class="spbwc-setting-row">
                                    <div class="spbwc-setting-row__label">
                                        <label for="spbwc_quote_admin_email">
                                            <?php esc_html_e( 'Notification Email', 'storelly-product-builder-for-woocommerce' ); ?>
                                        </label>
                                    </div>
                                    <div class="spbwc-setting-row__control">
                                        <input id="spbwc_quote_admin_email" type="email" name="admin_email"
                                            value="<?php echo esc_attr( $admin_email ); ?>"
                                            class="spbwc-input" style="width:300px;" />
                                    </div>
                                    <p class="spbwc-setting-row__hint"><?php esc_html_e( 'New quote requests are sent to this address. Defaults to the site admin email if left unchanged.', 'storelly-product-builder-for-woocommerce' ); ?></p>
                                </div>
                                <!-- Success Message -->
                                <div class="spbwc-setting-row">
                                    <div class="spbwc-setting-row__label">
                                        <label for="spbwc_quote_success_message">
                                            <?php esc_html_e( 'Success Message', 'storelly-product-builder-for-woocommerce' ); ?>
                                        </label>
                                    </div>
                                    <div class="spbwc-setting-row__control">
                                        <textarea id="spbwc_quote_success_message" name="success_message"
                                            rows="4" class="spbwc-input" style="width:420px;resize:vertical;"><?php echo esc_textarea( $success_message ); ?></textarea>
                                    </div>
                                    <p class="spbwc-setting-row__hint"><?php esc_html_e( 'Displayed on screen after the customer submits a quote request. Keep it short and reassuring.', 'storelly-product-builder-for-woocommerce' ); ?></p>
                                </div>
                                <!-- Default display mode -->
                                <div class="spbwc-setting-row">
                                    <div class="spbwc-setting-row__label">
                                        <label for="spbwc_quote_display_mode">
                                            <?php esc_html_e( 'Default display', 'storelly-product-builder-for-woocommerce' ); ?>
                                        </label>
                                    </div>
                                    <div class="spbwc-setting-row__control">
                                        <select id="spbwc_quote_display_mode" name="display_mode" class="spbwc-input" style="width:340px;">
                                            <option value="both" <?php selected( $display_mode, 'both' ); ?>><?php esc_html_e( 'Add to cart + Get Quote button', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                            <option value="replace" <?php selected( $display_mode, 'replace' ); ?>><?php esc_html_e( 'Get Quote replaces Add to cart (keep price)', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                            <option value="quote_only" <?php selected( $display_mode, 'quote_only' ); ?>><?php esc_html_e( 'Quote only — hide price & cart', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                        </select>
                                    </div>
                                    <p class="spbwc-setting-row__hint"><?php esc_html_e( 'How quote-enabled products appear by default. Each product can override this in its Storelly settings.', 'storelly-product-builder-for-woocommerce' ); ?></p>
                                </div>
                                <!-- Quote request flow (QF5): single product vs multi-product cart -->
                                <div class="spbwc-setting-row">
                                    <div class="spbwc-setting-row__label">
                                        <label for="spbwc_quote_mode"><?php esc_html_e( 'Request flow', 'storelly-product-builder-for-woocommerce' ); ?></label>
                                    </div>
                                    <div class="spbwc-setting-row__control">
                                        <select id="spbwc_quote_mode" name="quote_mode" class="spbwc-input" style="width:340px;">
                                            <option value="single" <?php selected( $quote_mode, 'single' ); ?>><?php esc_html_e( 'Single product — one quote per product page', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                            <option value="cart" <?php selected( $quote_mode, 'cart' ); ?>><?php esc_html_e( 'Quote cart — collect several products into one request', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                        </select>
                                    </div>
                                    <p class="spbwc-setting-row__hint"><?php esc_html_e( 'Single keeps the per-product quote popup. Quote cart shows an "Add to quote" action and a floating list so buyers can request several products at once.', 'storelly-product-builder-for-woocommerce' ); ?></p>
                                </div>
                                <!-- Standalone Request-a-Quote page (shortcode) -->
                                <div class="spbwc-setting-row">
                                    <div class="spbwc-setting-row__label">
                                        <?php esc_html_e( 'Standalone quote page', 'storelly-product-builder-for-woocommerce' ); ?>
                                    </div>
                                    <div class="spbwc-setting-row__control">
                                        <label class="spbwc-radio-group__option">
                                            <input type="checkbox" name="enable_quote_page" value="yes" <?php checked( $enable_quote_page, 'yes' ); ?> />
                                            <span class="spbwc-radio-group__lbl"><?php esc_html_e( 'Enable the [spbwc_quote_request] shortcode for a build-from-scratch quote page', 'storelly-product-builder-for-woocommerce' ); ?></span>
                                        </label>
                                    </div>
                                    <p class="spbwc-setting-row__hint">
                                        <?php esc_html_e( 'Place the shortcode [spbwc_quote_request] on any page to let buyers search products and build a quote without starting from a product page. Works with Quote cart mode.', 'storelly-product-builder-for-woocommerce' ); ?>
                                    </p>
                                </div>
                                <!-- Terms & Conditions URL (shown on the buyer Accept step) -->
                                <div class="spbwc-setting-row">
                                    <div class="spbwc-setting-row__label">
                                        <label for="spbwc_quote_terms_url">
                                            <?php esc_html_e( 'Terms & Conditions URL', 'storelly-product-builder-for-woocommerce' ); ?>
                                        </label>
                                    </div>
                                    <div class="spbwc-setting-row__control">
                                        <input id="spbwc_quote_terms_url" type="url" name="terms_url"
                                            value="<?php echo esc_attr( $terms_url ); ?>"
                                            class="spbwc-input" style="width:420px;" placeholder="https://" />
                                    </div>
                                    <p class="spbwc-setting-row__hint"><?php esc_html_e( 'Linked from the “I agree to the terms” checkbox when a customer accepts a quote. Leave empty to show plain text.', 'storelly-product-builder-for-woocommerce' ); ?></p>
                                </div>
                                <!-- Site-wide floating "Request a Quote" badge (M6) -->
                                <div class="spbwc-setting-row">
                                    <div class="spbwc-setting-row__label">
                                        <?php esc_html_e( 'Floating quote badge', 'storelly-product-builder-for-woocommerce' ); ?>
                                    </div>
                                    <div class="spbwc-setting-row__control">
                                        <label class="spbwc-radio-group__option">
                                            <input type="checkbox" name="enable_quote_badge" value="yes" <?php checked( $enable_quote_badge, 'yes' ); ?> />
                                            <span class="spbwc-radio-group__lbl"><?php esc_html_e( 'Show a floating "Request a Quote" button on every page', 'storelly-product-builder-for-woocommerce' ); ?></span>
                                        </label>
                                    </div>
                                    <p class="spbwc-setting-row__hint"><?php esc_html_e( 'Requires Get Quote enabled above. On product pages it opens the quote form; elsewhere it links to the URL below (or your shop).', 'storelly-product-builder-for-woocommerce' ); ?></p>
                                </div>
                                <div class="spbwc-setting-row">
                                    <div class="spbwc-setting-row__label">
                                        <label for="spbwc_quote_badge_label"><?php esc_html_e( 'Badge label', 'storelly-product-builder-for-woocommerce' ); ?></label>
                                    </div>
                                    <div class="spbwc-setting-row__control">
                                        <input id="spbwc_quote_badge_label" type="text" name="quote_badge_label" value="<?php echo esc_attr( $quote_badge_label ); ?>" class="spbwc-input" style="width:300px;" />
                                    </div>
                                </div>
                                <div class="spbwc-setting-row">
                                    <div class="spbwc-setting-row__label">
                                        <label for="spbwc_quote_badge_position"><?php esc_html_e( 'Badge position', 'storelly-product-builder-for-woocommerce' ); ?></label>
                                    </div>
                                    <div class="spbwc-setting-row__control">
                                        <select id="spbwc_quote_badge_position" name="quote_badge_position" class="spbwc-input" style="width:200px;">
                                            <option value="bottom-right" <?php selected( $quote_badge_position, 'bottom-right' ); ?>><?php esc_html_e( 'Bottom right', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                            <option value="bottom-left" <?php selected( $quote_badge_position, 'bottom-left' ); ?>><?php esc_html_e( 'Bottom left', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                            <option value="top-right" <?php selected( $quote_badge_position, 'top-right' ); ?>><?php esc_html_e( 'Top right', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                            <option value="top-left" <?php selected( $quote_badge_position, 'top-left' ); ?>><?php esc_html_e( 'Top left', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                        </select>
                                    </div>
                                </div>
                                <div class="spbwc-setting-row">
                                    <div class="spbwc-setting-row__label">
                                        <label for="spbwc_quote_badge_url"><?php esc_html_e( 'Badge link (non-product pages)', 'storelly-product-builder-for-woocommerce' ); ?></label>
                                    </div>
                                    <div class="spbwc-setting-row__control">
                                        <input id="spbwc_quote_badge_url" type="url" name="quote_badge_url" value="<?php echo esc_attr( $quote_badge_url ); ?>" class="spbwc-input" style="width:420px;" placeholder="<?php esc_attr_e( 'Leave empty to use your shop page', 'storelly-product-builder-for-woocommerce' ); ?>" />
                                    </div>
                                    <p class="spbwc-setting-row__hint"><?php esc_html_e( 'Where the floating badge sends visitors when they are not on a quote-enabled product page.', 'storelly-product-builder-for-woocommerce' ); ?></p>
                                </div>
                            </div>
                            <div class="spbwc-block__foot">
                                <button class="spbwc-cta-btn spbwc-cta-btn--solid" type="submit" name="spbwc_save_quote_settings" value="1">
                                    <span class="dashicons dashicons-saved" aria-hidden="true"></span>
                                    <?php esc_html_e( 'Save changes', 'storelly-product-builder-for-woocommerce' ); ?>
                                </button>
                            </div>
                        </form>
                    </div>
                    </div><!-- .spbwc-quotes-panel (get-quote) -->
                    <!-- ── Form Builder ────────────────────────────────── -->
                    <div class="spbwc-quotes-panel" data-panel="form-builder"<?php echo ( 'form-builder' !== $tab ) ? ' style="display:none;"' : ''; ?>>
                    <div class="spbwc-block">
                        <div class="spbwc-block__head">
                            <h3 class="spbwc-block__title">
                                <span class="dashicons dashicons-feedback" aria-hidden="true"></span>
                                <?php esc_html_e( 'Request Quote Form Builder', 'storelly-product-builder-for-woocommerce' ); ?>
                            </h3>
                        </div>
                        <form method="post">
                            <?php wp_nonce_field( 'spbwc_quote_form_action', 'spbwc_quote_form_nonce' ); ?>
                            <div class="spbwc-list-toolbar">
                                <input type="text" id="spbwc-new-field-name" class="spbwc-input" style="max-width:260px;flex:1;"
                                    placeholder="<?php esc_attr_e( 'Enter field name (e.g. company)', 'storelly-product-builder-for-woocommerce' ); ?>" />
                                <button type="button" class="spbwc-cta-btn spbwc-cta-btn--ghost" id="spbwc-add-quote-field">
                                    <span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
                                    <?php esc_html_e( 'Add field', 'storelly-product-builder-for-woocommerce' ); ?>
                                </button>
                            </div>
                            <div class="spbwc-block__body--flush">
                                <table class="spbwc-admin-table spbwc-qf-table" id="spbwc-quote-fields-table">
                                    <thead>
                                        <tr>
                                            <th style="width:36px;">&nbsp;</th>
                                            <th><?php esc_html_e( 'Name', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                            <th><?php esc_html_e( 'Type', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                            <th><?php esc_html_e( 'Label', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                            <th><?php esc_html_e( 'Placeholder', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                            <th><?php esc_html_e( 'Validation', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                            <th><?php esc_html_e( 'Required', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                            <th><?php esc_html_e( 'Enabled', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                            <th><?php esc_html_e( 'Actions', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php $index = 0; ?>
                                        <?php foreach ( (array) $form_fields as $field ) : ?>
                                            <tr>
                                                <td><span class="dashicons dashicons-menu" style="cursor:move;color:var(--nbd-st-text-mute);" aria-hidden="true"></span></td>
                                                <td><input type="text" name="field_name[]" class="spbwc-qf-input" value="<?php echo esc_attr( isset( $field['name'] ) ? $field['name'] : '' ); ?>" /></td>
                                                <td>
                                                    <select name="field_type[]" class="spbwc-qf-select spbwc-qf-type">
                                                        <option value="text"     <?php selected( isset( $field['type'] ) ? $field['type'] : '', 'text' ); ?>><?php esc_html_e( 'Text', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                                        <option value="email"    <?php selected( isset( $field['type'] ) ? $field['type'] : '', 'email' ); ?>><?php esc_html_e( 'Email', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                                        <option value="tel"      <?php selected( isset( $field['type'] ) ? $field['type'] : '', 'tel' ); ?>><?php esc_html_e( 'Phone', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                                        <option value="textarea" <?php selected( isset( $field['type'] ) ? $field['type'] : '', 'textarea' ); ?>><?php esc_html_e( 'Textarea', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                                        <option value="select"   <?php selected( isset( $field['type'] ) ? $field['type'] : '', 'select' ); ?>><?php esc_html_e( 'Select', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                                        <option value="file"     <?php selected( isset( $field['type'] ) ? $field['type'] : '', 'file' ); ?>><?php esc_html_e( 'File upload', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                                    </select>
                                                </td>
                                                <td><input type="text" name="field_label[]" class="spbwc-qf-input" value="<?php echo esc_attr( isset( $field['label'] ) ? $field['label'] : '' ); ?>" /></td>
                                                <td><input type="text" name="field_placeholder[]" class="spbwc-qf-input" value="<?php echo esc_attr( isset( $field['placeholder'] ) ? $field['placeholder'] : '' ); ?>" /></td>
                                                <td>
                                                    <select name="field_validation[]" class="spbwc-qf-select">
                                                        <option value=""      <?php selected( isset( $field['validation'] ) ? $field['validation'] : '', '' ); ?>><?php esc_html_e( 'None', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                                        <option value="email" <?php selected( isset( $field['validation'] ) ? $field['validation'] : '', 'email' ); ?>><?php esc_html_e( 'Email', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                                        <option value="phone" <?php selected( isset( $field['validation'] ) ? $field['validation'] : '', 'phone' ); ?>><?php esc_html_e( 'Phone', 'storelly-product-builder-for-woocommerce' ); ?></option>
                                                    </select>
                                                </td>
                                                <td style="text-align:center;"><input type="checkbox" name="field_required[]" value="<?php echo esc_attr( (string) $index ); ?>" <?php checked( isset( $field['required'] ) ? $field['required'] : '0', '1' ); ?> /></td>
                                                <td style="text-align:center;"><input type="checkbox" name="field_enabled[]"  value="<?php echo esc_attr( (string) $index ); ?>" <?php checked( isset( $field['enabled'] ) ? $field['enabled'] : '1', '1' ); ?> /></td>
                                                <td>
                                                    <button type="button" class="spbwc-cta-btn spbwc-cta-btn--ghost spbwc-cta-btn--sm spbwc-remove-field">
                                                        <span class="dashicons dashicons-trash" aria-hidden="true"></span>
                                                    </button>
                                                </td>
                                            </tr>
                                            <?php
                                            $spbwc_is_file   = ( isset( $field['type'] ) && 'file' === $field['type'] );
                                            $spbwc_is_select = ( isset( $field['type'] ) && 'select' === $field['type'] );
                                            ?>
                                            <tr class="spbwc-qf-config-row"<?php echo ( $spbwc_is_file || $spbwc_is_select ) ? '' : ' style="display:none;"'; ?>>
                                                <td></td>
                                                <td colspan="8">
                                                    <div class="spbwc-qf-selcfg"<?php echo $spbwc_is_select ? '' : ' style="display:none;"'; ?>>
                                                        <label class="spbwc-qf-filecfg__item spbwc-qf-filecfg__item--wide">
                                                            <span><?php esc_html_e( 'Choices (one per line)', 'storelly-product-builder-for-woocommerce' ); ?></span>
                                                            <textarea name="field_options[]" rows="4" placeholder="<?php esc_attr_e( 'Small, Medium, Large', 'storelly-product-builder-for-woocommerce' ); ?>"><?php echo esc_textarea( isset( $field['options'] ) ? (string) $field['options'] : '' ); ?></textarea>
                                                        </label>
                                                    </div>
                                                    <div class="spbwc-qf-filecfg"<?php echo $spbwc_is_file ? '' : ' style="display:none;"'; ?>>
                                                        <label class="spbwc-qf-filecfg__item">
                                                            <input type="checkbox" name="field_allow_multiple[]" value="<?php echo esc_attr( (string) $index ); ?>" <?php checked( isset( $field['allow_multiple'] ) ? $field['allow_multiple'] : '0', '1' ); ?> />
                                                            <span><?php esc_html_e( 'Allow multiple files', 'storelly-product-builder-for-woocommerce' ); ?></span>
                                                        </label>
                                                        <label class="spbwc-qf-filecfg__item">
                                                            <span><?php esc_html_e( 'Max files', 'storelly-product-builder-for-woocommerce' ); ?></span>
                                                            <input type="number" min="1" step="1" name="field_max_files[]" value="<?php echo esc_attr( isset( $field['max_files'] ) ? (string) $field['max_files'] : '5' ); ?>" style="width:80px;" />
                                                        </label>
                                                        <label class="spbwc-qf-filecfg__item">
                                                            <span><?php esc_html_e( 'Max size (MB)', 'storelly-product-builder-for-woocommerce' ); ?></span>
                                                            <input type="number" min="0" step="1" name="field_max_size[]" value="<?php echo esc_attr( isset( $field['max_size'] ) ? (string) $field['max_size'] : '10' ); ?>" style="width:90px;" />
                                                        </label>
                                                        <label class="spbwc-qf-filecfg__item spbwc-qf-filecfg__item--wide">
                                                            <span><?php esc_html_e( 'Allowed extensions', 'storelly-product-builder-for-woocommerce' ); ?></span>
                                                            <input type="text" name="field_allow_type[]" value="<?php echo esc_attr( isset( $field['allow_type'] ) ? (string) $field['allow_type'] : '' ); ?>" placeholder="pdf,ai,png,jpg" />
                                                        </label>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php $index++; ?>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="spbwc-block__foot">
                                <button class="spbwc-cta-btn spbwc-cta-btn--solid" type="submit" name="spbwc_save_quote_form" value="1">
                                    <span class="dashicons dashicons-saved" aria-hidden="true"></span>
                                    <?php esc_html_e( 'Save changes', 'storelly-product-builder-for-woocommerce' ); ?>
                                </button>
                            </div>
                        </form>
                    </div>
                    </div><!-- .spbwc-quotes-panel (form-builder) -->
                    <?php if ( class_exists( 'SPBWC_Quote_Import' ) ) : ?>
                    <!-- ── Import quotes ───────────────────────────────── -->
                    <div class="spbwc-quotes-panel" data-panel="import"<?php echo ( 'import' !== $tab ) ? ' style="display:none;"' : ''; ?>>
                        <?php SPBWC_Quote_Import::render_tab(); ?>
                    </div><!-- .spbwc-quotes-panel (import) -->
                    <?php endif; ?>
                    <script>
                        (function($){
                            // Count only the main field rows (config rows are paired siblings).
                            function nextIndex(){ return $('#spbwc-quote-fields-table tbody tr').not('.spbwc-qf-config-row').length; }
                            function buildRow(name){
                                var idx = nextIndex();
                                var label = name ? name.replace(/_/g, ' ').replace(/\b\w/g, function(l){ return l.toUpperCase(); }) : '';
                                var main = '<tr>'
                                    + '<td><span class="dashicons dashicons-menu" style="cursor:move;color:var(--nbd-st-text-mute);"></span></td>'
                                    + '<td><input type="text" name="field_name[]" class="spbwc-qf-input" value="'+ (name || '') +'" /></td>'
                                    + '<td><select name="field_type[]" class="spbwc-qf-select spbwc-qf-type"><option value="text">Text</option><option value="email">Email</option><option value="tel">Phone</option><option value="textarea">Textarea</option><option value="select">Select</option><option value="file">File upload</option></select></td>'
                                    + '<td><input type="text" name="field_label[]" class="spbwc-qf-input" value="'+ label +'" /></td>'
                                    + '<td><input type="text" name="field_placeholder[]" class="spbwc-qf-input" value="" /></td>'
                                    + '<td><select name="field_validation[]" class="spbwc-qf-select"><option value="">None</option><option value="email">Email</option><option value="phone">Phone</option></select></td>'
                                    + '<td style="text-align:center;"><input type="checkbox" name="field_required[]" value="'+ idx +'" /></td>'
                                    + '<td style="text-align:center;"><input type="checkbox" name="field_enabled[]" value="'+ idx +'" checked /></td>'
                                    + '<td><button type="button" class="spbwc-cta-btn spbwc-cta-btn--ghost spbwc-cta-btn--sm spbwc-remove-field"><span class="dashicons dashicons-trash"></span></button></td>'
                                    + '</tr>';
                                var cfg = '<tr class="spbwc-qf-config-row" style="display:none;">'
                                    + '<td></td><td colspan="8"><div class="spbwc-qf-selcfg" style="display:none;"><label class="spbwc-qf-filecfg__item spbwc-qf-filecfg__item--wide"><span>Choices (one per line)</span><textarea name="field_options[]" rows="4"></textarea></label></div>'
                                    + '<div class="spbwc-qf-filecfg" style="display:none;">'
                                    + '<label class="spbwc-qf-filecfg__item"><input type="checkbox" name="field_allow_multiple[]" value="'+ idx +'" /> <span>Allow multiple files</span></label>'
                                    + '<label class="spbwc-qf-filecfg__item"><span>Max files</span><input type="number" min="1" step="1" name="field_max_files[]" value="5" style="width:80px;" /></label>'
                                    + '<label class="spbwc-qf-filecfg__item"><span>Max size (MB)</span><input type="number" min="0" step="1" name="field_max_size[]" value="10" style="width:90px;" /></label>'
                                    + '<label class="spbwc-qf-filecfg__item spbwc-qf-filecfg__item--wide"><span>Allowed extensions</span><input type="text" name="field_allow_type[]" value="" placeholder="pdf,ai,png,jpg" /></label>'
                                    + '</div></td></tr>';
                                return main + cfg;
                            }
                            $('#spbwc-add-quote-field').on('click', function(){
                                var val = ($('#spbwc-new-field-name').val() || '').toLowerCase().replace(/[^a-z0-9_]/g, '_').replace(/^_+|_+$/g, '');
                                // Always add a row — if no name was typed, generate one so the
                                // button never appears dead. The merchant can rename it inline.
                                var name = val || ('field_' + (nextIndex() + 1));
                                var $rows = $(buildRow(name));
                                $('#spbwc-quote-fields-table tbody').append($rows);
                                $('#spbwc-new-field-name').val('');
                                // Focus the new row's name input so it's ready to edit.
                                $rows.filter('tr').not('.spbwc-qf-config-row')
                                    .find('input[name="field_name[]"]').trigger('focus').trigger('select');
                            });
                            // Pressing Enter in the name box adds the field too.
                            $('#spbwc-new-field-name').on('keydown', function(e){
                                if (e.key === 'Enter' || e.keyCode === 13) {
                                    e.preventDefault();
                                    $('#spbwc-add-quote-field').trigger('click');
                                }
                            });
                            // Remove a field: drop its main row AND its paired config row.
                            $(document).on('click', '.spbwc-remove-field', function(){
                                var $row = $(this).closest('tr');
                                $row.next('.spbwc-qf-config-row').remove();
                                $row.remove();
                            });
                            // Toggle the file-config row when the type select changes.
                            $(document).on('change', '.spbwc-qf-type', function(){
                                var $cfg = $(this).closest('tr').next('.spbwc-qf-config-row');
                                var type = $(this).val();
                                $cfg.toggle( type === 'file' || type === 'select' );
                                $cfg.find('.spbwc-qf-filecfg').toggle( type === 'file' );
                                $cfg.find('.spbwc-qf-selcfg').toggle( type === 'select' );
                            });
                        })(jQuery);
                    </script>

            </div>
            <script>
            (function () {
                'use strict';

                /* ── i18n ─────────────────────────────────────────────── */
                var i18n = {
                    saving:  <?php echo wp_json_encode( __( 'Saving…', 'storelly-product-builder-for-woocommerce' ) ); ?>,
                    saved:   <?php echo wp_json_encode( __( 'Saved successfully.', 'storelly-product-builder-for-woocommerce' ) ); ?>,
                    failed:  <?php echo wp_json_encode( __( 'Save failed. Please try again.', 'storelly-product-builder-for-woocommerce' ) ); ?>,
                    network: <?php echo wp_json_encode( __( 'Network error. Please check your connection.', 'storelly-product-builder-for-woocommerce' ) ); ?>
                };

                /* ── Toast ────────────────────────────────────────────── */
                function spbwcToast( type, msg ) {
                    var prev = document.getElementById( 'spbwc-toast' );
                    if ( prev ) { clearTimeout( prev._t ); prev.remove(); }
                    var el = document.createElement( 'div' );
                    el.id = 'spbwc-toast';
                    el.className = 'spbwc-toast spbwc-toast--' + type;
                    el.innerHTML =
                        '<span class="dashicons ' +
                        ( type === 'success' ? 'dashicons-yes-alt' : 'dashicons-warning' ) +
                        ' spbwc-toast__icon" aria-hidden="true"></span>' +
                        '<span>' + msg + '</span>' +
                        '<button class="spbwc-toast__close" aria-label="Close">×</button>';
                    document.body.appendChild( el );
                    el.querySelector( '.spbwc-toast__close' ).onclick = function () { dismiss( el ); };
                    requestAnimationFrame( function () {
                        requestAnimationFrame( function () { el.classList.add( 'is-visible' ); } );
                    } );
                    el._t = setTimeout( function () { dismiss( el ); }, 4500 );
                }

                function dismiss( el ) {
                    el.classList.remove( 'is-visible' );
                    setTimeout( function () { if ( el.parentNode ) { el.remove(); } }, 400 );
                }

                /* ── AJAX save ────────────────────────────────────────── */
                function spbwcAjaxSave( form, btn ) {
                    var origHTML = btn.innerHTML;
                    btn.classList.add( 'is-saving' );
                    btn.innerHTML = '<span class="dashicons dashicons-update"></span> ' + i18n.saving;

                    fetch( window.location.href, {
                        method: 'POST',
                        body: new FormData( form ),
                        credentials: 'same-origin'
                    } )
                    .then( function ( r ) { return r.text(); } )
                    .then( function ( html ) {
                        btn.classList.remove( 'is-saving' );
                        btn.innerHTML = origHTML;
                        var doc = ( new DOMParser() ).parseFromString( html, 'text/html' );
                        if ( doc.querySelector( '.notice-error, .error' ) ) {
                            var errEl = doc.querySelector( '.notice-error p, .error p' );
                            spbwcToast( 'error', errEl ? errEl.textContent.trim() : i18n.failed );
                        } else {
                            spbwcToast( 'success', i18n.saved );
                        }
                    } )
                    .catch( function () {
                        btn.classList.remove( 'is-saving' );
                        btn.innerHTML = origHTML;
                        spbwcToast( 'error', i18n.network );
                    } );
                }

                /* ── Attach AJAX save to quote forms ──────────────────── */
                [ 'spbwc_save_quote_settings', 'spbwc_save_quote_form' ].forEach( function ( btnName ) {
                    var submitBtn = document.querySelector( 'button[name="' + btnName + '"]' );
                    if ( ! submitBtn ) { return; }
                    var form = submitBtn.closest( 'form' );
                    if ( ! form ) { return; }
                    form.addEventListener( 'submit', function ( e ) {
                        e.preventDefault();
                        spbwcAjaxSave( form, submitBtn );
                    } );
                } );

                /* ── Tab switching ────────────────────────────────────── */
                var nav = document.getElementById( 'spbwc-quotes-nav' );
                if ( nav ) {
                    nav.addEventListener( 'click', function ( e ) {
                        var link = e.target.closest( '[data-tab]' );
                        if ( ! link ) { return; }
                        e.preventDefault();
                        var target = link.getAttribute( 'data-tab' );
                        nav.querySelectorAll( '.nav-tab' ).forEach( function ( t ) {
                            t.classList.toggle( 'nav-tab-active', t === link );
                        } );
                        document.querySelectorAll( '.spbwc-quotes-panel' ).forEach( function ( p ) {
                            p.style.display = ( p.dataset.panel === target ) ? '' : 'none';
                        } );
                        if ( history.replaceState ) {
                            var url = new URL( location.href );
                            url.searchParams.set( 'tab', target );
                            history.replaceState( null, '', url.toString() );
                        }
                    } );
                }

            }());
            </script>
            <?php
        }
        private function spbwc_get_default_quote_form_fields() {
            return array(
                'first_name' => array(
                    'name'        => 'first_name',
                    'type'        => 'text',
                    'label'       => 'First Name',
                    'placeholder' => '',
                    'validation'  => '',
                    'required'    => '1',
                    'enabled'     => '1',
                ),
                'last_name' => array(
                    'name'        => 'last_name',
                    'type'        => 'text',
                    'label'       => 'Last Name',
                    'placeholder' => '',
                    'validation'  => '',
                    'required'    => '1',
                    'enabled'     => '1',
                ),
                'email' => array(
                    'name'        => 'email',
                    'type'        => 'email',
                    'label'       => 'Email',
                    'placeholder' => '',
                    'validation'  => 'email',
                    'required'    => '1',
                    'enabled'     => '1',
                ),
                'message' => array(
                    'name'        => 'message',
                    'type'        => 'textarea',
                    'label'       => 'Message',
                    'placeholder' => '',
                    'validation'  => '',
                    'required'    => '0',
                    'enabled'     => '1',
                ),
            );
        }
        public function spbwc_system_infor() {
            if ( ! current_user_can( 'spbwc_manage_product_builder' ) ) {
                wp_die( esc_html__( 'You do not have permission to access this page.', 'storelly-product-builder-for-woocommerce' ) );
            }
            global $wp_version; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core global variable.
            $upload_dir = wp_upload_dir();
            $memory_limit = ini_get( 'memory_limit' );
            $max_execution_time = ini_get( 'max_execution_time' );
            $max_input_vars = ini_get( 'max_input_vars' );
            $max_upload_size = size_format( wp_max_upload_size() );
            $timezone = wp_timezone_string();
            $theme = wp_get_theme();
            $active_plugins = (array) get_option( 'active_plugins', array() );
            ?>
            <div class="wrap spbwc-settings-wrap">
                <header class="spbwc-page-hero">
                    <div class="spbwc-page-hero__grid">
                        <div class="spbwc-page-hero__body">
                            <div class="spbwc-page-hero__eyebrow">
                                <span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span>
                                <?php esc_html_e( 'Storelly Product Builder', 'storelly-product-builder-for-woocommerce' ); ?>
                            </div>
                            <h1 class="spbwc-page-hero__title">
                                <span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
                                <?php esc_html_e( 'System Information', 'storelly-product-builder-for-woocommerce' ); ?>
                            </h1>
                            <p class="spbwc-page-hero__subtitle">
                                <?php esc_html_e( 'Environment details useful when reporting an issue or contacting support.', 'storelly-product-builder-for-woocommerce' ); ?>
                            </p>
                        </div>
                    </div>
                </header>
                <?php if ( class_exists( 'SPBWC_Settings_Tabs' ) ) { SPBWC_Settings_Tabs::render( 'system' ); } ?>

                <div class="spbwc-block">
                    <div class="spbwc-block__body--flush">
                        <table class="spbwc-admin-table spbwc-sysinfo-table">
                    <tbody>
                        <tr><th><?php esc_html_e( 'Plugin Version', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( SPBWC_PB_VERSION ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'WordPress Version', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( $wp_version ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'WooCommerce Version', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( defined( 'WC_VERSION' ) ? WC_VERSION : 'N/A' ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'PHP Version', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( phpversion() ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'MySQL Version', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( ! empty( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb']->db_version() : 'N/A' ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'Site URL', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( site_url() ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'Home URL', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( home_url() ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'WP Debug', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? 'Enabled' : 'Disabled' ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'WP Memory Limit', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : 'N/A' ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'PHP Memory Limit', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( $memory_limit ? $memory_limit : 'N/A' ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'PHP Max Execution Time', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( $max_execution_time ? $max_execution_time . 's' : 'N/A' ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'PHP Max Input Vars', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( $max_input_vars ? $max_input_vars : 'N/A' ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'Max Upload Size', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( $max_upload_size ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'Timezone', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( $timezone ? $timezone : 'UTC' ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'Theme', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'Uploads Base Directory', 'storelly-product-builder-for-woocommerce' ); ?></th><td><code><?php echo esc_html( isset( $upload_dir['basedir'] ) ? $upload_dir['basedir'] : '' ); ?></code></td></tr>
                        <tr><th><?php esc_html_e( 'Uploads Base URL', 'storelly-product-builder-for-woocommerce' ); ?></th><td><code><?php echo esc_html( isset( $upload_dir['baseurl'] ) ? $upload_dir['baseurl'] : '' ); ?></code></td></tr>
                        <tr><th><?php esc_html_e( 'Storelly Data Directory', 'storelly-product-builder-for-woocommerce' ); ?></th><td><code><?php echo esc_html( SPBWC_PB_DATA_DIR ); ?></code></td></tr>
                        <tr><th><?php esc_html_e( 'Storelly Data URL', 'storelly-product-builder-for-woocommerce' ); ?></th><td><code><?php echo esc_html( SPBWC_PB_DATA_URL ); ?></code></td></tr>
                        <tr><th><?php esc_html_e( 'Active Plugins', 'storelly-product-builder-for-woocommerce' ); ?></th><td><?php echo esc_html( (string) count( $active_plugins ) ); ?></td></tr>
                    </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php
        }
        public function spbwc_about() {
            if ( ! current_user_can( 'spbwc_manage_product_builder' ) ) {
                wp_die( esc_html__( 'You do not have permission to access this page.', 'storelly-product-builder-for-woocommerce' ) );
            }
            global $wp_version; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core global.
            $sys_url   = admin_url( 'admin.php?page=' . SPBWC_PB_OPTIONS_SLUG . '/system-infor' );
            $setup_url = admin_url( 'admin.php?page=' . SPBWC_PB_OPTIONS_SLUG . '/global-import' );
            $facts = array(
                array( 'label' => __( 'Plugin', 'storelly-product-builder-for-woocommerce' ),      'value' => SPBWC_PB_VERSION ),
                array( 'label' => __( 'WordPress', 'storelly-product-builder-for-woocommerce' ),   'value' => $wp_version ),
                array( 'label' => __( 'WooCommerce', 'storelly-product-builder-for-woocommerce' ), 'value' => defined( 'WC_VERSION' ) ? WC_VERSION : 'N/A' ),
                array( 'label' => __( 'PHP', 'storelly-product-builder-for-woocommerce' ),          'value' => phpversion() ),
            );
            ?>
            <div class="wrap spbwc-settings-wrap spbwc-about-wrap">
                <header class="spbwc-page-hero">
                    <div class="spbwc-page-hero__grid">
                        <div class="spbwc-page-hero__body">
                            <div class="spbwc-page-hero__eyebrow">
                                <span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span>
                                <?php esc_html_e( 'Storelly Product Builder', 'storelly-product-builder-for-woocommerce' ); ?>
                            </div>
                            <h1 class="spbwc-page-hero__title">
                                <span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
                                <?php esc_html_e( 'About', 'storelly-product-builder-for-woocommerce' ); ?>
                            </h1>
                            <p class="spbwc-page-hero__subtitle">
                                <?php esc_html_e( 'Advanced product builder, pricing options, quotes and custom orders for WooCommerce.', 'storelly-product-builder-for-woocommerce' ); ?>
                            </p>
                        </div>
                    </div>
                </header>
                <?php if ( class_exists( 'SPBWC_Settings_Tabs' ) ) { SPBWC_Settings_Tabs::render( 'about' ); } ?>

                <!-- Brand intro -->
                <section class="spbwc-block spbwc-about-intro">
                    <div class="spbwc-block__body spbwc-about-intro__body">
                        <span class="spbwc-about-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" width="304" height="243"><path fill="none" d="M0 0h304v243h-40a768 768 0 0 1 6.539-3.24c3.164-2.263 4.182-4.425 5.844-7.932l.888-1.857c3.443-7.3 6.532-14.758 9.604-22.221q1.304-3.145 2.61-6.29 1.162-2.803 2.32-5.61c.686-1.636 1.401-3.263 2.195-4.85h-11l-1.898 4.559-2.477 5.879-1.25 3.01-1.21 2.86-1.112 2.65C274 212 274 212 272 213c-1.51-3.267-3.006-6.539-4.5-9.812l-1.3-2.815-1.231-2.705-1.143-2.491C263 193 263 193 263 190h-13l1.723 3.594c3.85 8.06 7.678 16.133 11.34 24.281l.904 1.959c1.558 3.515 2.484 6.312 2.033 10.166-1.125 1.813-1.125 1.813-3 3-3.543.302-6.604.045-10-1l-3 7 9 3v1H0zm147.688 7.375-3.211 1.703L141 11l-1.778.979a941 941 0 0 0-11.925 6.71 4233 4233 0 0 1-7.39 4.206A2241 2241 0 0 0 94.25 37.688l-2.185 1.279C87.122 41.878 87.122 41.878 86 43c-.104 2.51-.144 4.992-.142 7.501l-.01 2.38a2319 2319 0 0 0-.017 5.134q-.012 4.059-.041 8.118c-.053 7.696-.1 15.392-.116 23.089-.01 4.702-.04 9.404-.081 14.106q-.02 2.692-.015 5.385c.002 2.51-.02 5.017-.048 7.527l.02 2.257c-.092 5.056-.092 5.056-2.583 7.488L81 127c.09 1.758.09 1.758 1 4 2.176 1.475 4.24 2.676 6.563 3.875q2.21 1.192 4.417 2.39l2.443 1.319c4.706 2.586 9.323 5.322 13.952 8.041a4710 4710 0 0 0 30.16 17.489l3.133 1.804 2.759 1.587C148 169 148 169 150.52 170.818 153 172 153 172 155.5 171.356L158 170l2.434-1.258 2.574-1.437c.973-.543 1.946-1.087 2.95-1.646l3.167-1.784 3.314-1.86c9.432-5.322 18.752-10.821 28.05-16.374 6.91-4.122 13.852-8.167 20.933-11.992 2.919-1.599 5.393-3.112 7.578-5.649l-2.959-1.512C223 124 223 124 222.288 120.478a104 104 0 0 1 .05-4.288l.002-2.372q.008-2.544.054-5.089c.048-2.686.057-5.37.056-8.058.005-6.671.071-13.341.144-20.012.061-5.638.095-11.275.089-16.914.008-2.645.058-5.287.109-7.931q.003-2.438 0-4.874l.076-2.222c-.04-2.965-.27-5.108-2.391-7.27A49 49 0 0 0 215 38l-2.506-1.375-2.283-1.07c-5.334-2.584-10.455-5.467-15.586-8.43l-2.774-1.592a1297 1297 0 0 1-14.726-8.596C173.164 14.61 169.248 12.735 165 11l-5-3h-2V6c-4.334-1.296-6.365-.736-10.312 1.375M214 176v52h11v-52zm20 0v52h11v-52zM17 186c-2.217 3.73-2.28 6.89-1.602 11.074 1.334 4.269 4.555 6.34 8.293 8.434 3.611 1.628 7.223 2.639 11.059 3.554 6.98 1.669 6.98 1.669 9.25 3.938.125 2.625.125 2.625 0 5-9.443 2.29-17.483.259-26-4l-5 9 3.125 1.875 1.758 1.055c5.68 2.871 10.745 3.435 16.992 3.445l2.316.074c5.715.03 10.04-1.251 14.809-4.449 4.305-4.636 5.322-7.573 5.203-13.75-.294-3.253-.99-4.829-3.203-7.25-6.112-3.879-12.73-5.342-19.707-6.973-3.077-.96-4.38-1.516-6.293-4.027.813-1.937.813-1.937 2-4 7.42-2.473 13.87-.454 21 2 4.045-5.394 4.045-5.394 3.844-8.094C54 181 54 181 50.437 179.25c-4.483-1.31-8.917-1.567-13.562-1.625l-2.026-.042C27.3 177.653 21.873 180.152 17 186m48-5v9h-7v9l6 1 .028 1.94c.054 2.917.138 5.832.222 8.748l.043 3.052c.247 7.47.247 7.47 2.504 11.342 3.907 3.401 6.517 4.196 11.703 4.168l2.844.016c2.696-.27 4.345-.893 6.656-2.266l-2-8-2.875.063C80 219 80 219 78 218c-1.206-3.619-1.108-6.925-1.062-10.687l.013-2.127q.02-2.594.049-5.186l9-1v-8l-10-1v-9zm28 16c-3.655 5.352-4.44 9.517-4 16 2.356 6.833 5.444 11.722 12 15 6.671 2.11 15.18 2.293 21.563-.687 5.561-3.365 8.112-7.806 9.96-13.91 1.075-5.418.318-9.784-2.21-14.653-4.728-5.622-9.183-9.266-16.633-9.969-8.643-.317-15 1.403-20.68 8.219m77.063-1c-4.373 6.36-4.87 11.306-4.063 19 1.719 5.41 5.478 8.834 10 12 4.43 1.795 8.233 2.297 13 2.313l3.563.05c3.794-.4 6.194-1.383 9.437-3.363 1.375-2.187 1.375-2.187 2-4l-4-5-2.437 1c-5.387 1.512-10.281 1.971-15.5-.25C180 216 180 216 178 212h29c0-12.601 0-12.601-5-18-9.635-7.273-23.663-7.532-31.937 2M152 192l-1 1-1-3h-12v38h12l.148-4.453.227-5.797c.03-.968.062-1.936.094-2.934l.117-2.832.095-2.602c.34-2.542.985-4.204 2.319-6.382 3.333-2.346 7.025-2.541 11-3v-10c-4.795-1.598-7.6-.2-12 2" id="svg-layer-0" style="pointer-events: all; fill: none;"></path><path fill="#305C83" d="M158 6v2l2.063.75c3.506 1.492 6.653 3.318 9.937 5.25v2l2.125.75c7.986 3.472 7.986 3.472 9.875 7.25.07 1.874.084 3.75.063 5.625l-.028 3.04L182 35h2v9h-2v13h2v5l-5 2v2q5.922-3.25 11.84-6.506l4.015-2.205a3931 3931 0 0 0 5.825-3.203l1.917-1.054a228 228 0 0 0 13.357-8.014C218 44 218 44 222 44v63c-2.36-2.36-2.332-3.124-2.633-6.352l-.254-2.578-.238-2.695-.262-2.719A954 954 0 0 1 218 86l-3-1v-1l-6-1v-3l-2 1-2-3-3-1-2 4h-5l-1-4c-2.791 1.207-4.605 2.217-6 4.98-.73 1.985-1.371 4.001-2 6.02h-2v2l-6-1 2-1c1.627-3.56 2.79-7.282 4-11h-2v-4h-6v2c-1.014-.23-2.029-.461-3.074-.7-4.688-.358-6.684.598-10.738 2.888l-3.395 1.855c-2.704 1.895-3.728 2.896-4.793 5.957l-.632-2.278c-1.806-3.593-3.705-4.431-7.25-6.273l-3.536-1.865-3.707-1.897q-1.867-.975-3.73-1.955Q130.582 68.346 126 66l3-1v-5h-2V49h2v-5l-3-1V32h2l1-5h-2v-3l-11 4-1-2 2.832-1.582 3.98-2.23 2.136-1.198c6.656-3.744 13.259-7.577 19.842-11.446l2.323-1.357 2.056-1.207C151.876 4.995 154.008 5.03 158 6" id="svg-layer-1" style="pointer-events: all;"></path><path fill="#254266" d="m174 74 2 1v-2h6v4h2c.255 3.063.278 4.576-1.437 7.188L181 86l-1 2-1.875.25C176 89 176 89 174.25 91.5c-1.36 3.808-1.392 6.478-1.062 10.45-.244 2.664-1.27 3.274-3.188 5.05-.687 3.188-.687 3.188-1 6h3l2 2c1.317.697 2.65 1.37 4 2l-1 8c2.867-.573 3.861-.861 6-3 2.625.375 2.625.375 5 1v3c2.875-.5 2.875-.5 6-2 .739-2.04 1.066-4.022 1.441-6.156C196 116 196 116 198.5 114.5c2.5-.5 2.5-.5 4.5-.5 1.688-2.125 1.688-2.125 3-5l-.5-2.937c-.653-4.002.423-5.65 2.5-9.063l1.688-2.062c1.656-2.446 1.553-4.046 1.312-6.938l-4 1c-2.125-4.625-2.125-4.625-1-8h2l1-2 1 3c3.438 1.125 3.438 1.125 7 2l2 1c.395 1.918.395 1.918.598 4.402l.24 2.698.225 2.838q.23 2.764.472 5.527l.2 2.488C221 105 221 105 222 107c.31 2.61.508 5.13.625 7.75l.215 2.133c.082 2.322-.028 3.933-.84 6.117-2.673 2.59-5.739 4.243-9 6q-2.28 1.34-4.559 2.684-2.436 1.38-4.879 2.754l-5.519 3.128-2.944 1.669c-6.672 3.8-13.31 7.66-19.952 11.513-3.044 1.76-6.095 3.507-9.147 5.252l-3.112 1.813-2.974 1.695-2.65 1.528C155 162 155 162 152 161l2-1-.013-2.814q-.06-13.131-.09-26.263-.015-6.752-.048-13.502-.032-6.517-.039-13.033-.005-2.485-.021-4.97c-.015-2.322-.017-4.643-.016-6.966l-.022-2.07c.017-3.893.392-6.935 2.249-10.382 2.863-2.055 2.863-2.055 6.313-3.875l3.425-1.867c3.456-1.333 4.822-1.44 8.262-.258" id="svg-layer-2" style="pointer-events: all;"></path><path fill="#6DADD4" d="m86 43 3 1 .031 2.365q.147 11.036.308 22.07.084 5.674.158 11.347.072 5.475.156 10.951.03 2.088.056 4.177.038 2.926.086 5.853c.015 1.11.03 2.22.047 3.364C90 107 90 107 91 111l16 1 2-4 .96 1.793c3.734 6.321 7.86 10.146 15.04 12.207 2.305-.383 2.305-.383 4-1v2l-3 1c-1.387 1.41-1.387 1.41-2.687 3.063L121 130l1.828-1.277 2.422-1.66 2.39-1.653c2.36-1.41 2.36-1.41 4.594-1.914L134 123l1-3c3 1 3 1 4 3l3.125-.187C146 123 146 123 152 126l1-32h1v65c-3.361-1.345-6.316-2.623-9.457-4.328l-2.586-1.403-2.77-1.519-2.906-1.589c-10.32-5.677-20.469-11.637-30.621-17.606-4.755-2.78-9.547-5.493-14.344-8.2C89 123 89 123 88 122a134 134 0 0 1-.19-6.232l-.025-1.971q-.025-2.125-.045-4.25-.032-3.36-.077-6.718-.088-7.134-.163-14.266c-.06-5.506-.121-11.01-.192-16.516-.027-2.21-.047-4.42-.068-6.63l-.05-4.055-.039-3.585C87 55 87 55 86 53a95 95 0 0 1-.062-5.125l.027-2.758z" id="svg-layer-3" style="pointer-events: all;"></path><path fill="#A1D3EA" d="M89 45c3.608 1.443 6.792 2.883 10.176 4.723l2.983 1.617 3.153 1.722 3.265 1.777c12.043 6.569 23.978 13.307 35.86 20.161l2.535 1.46 2.337 1.353 2.087 1.207C153 80 153 80 154 81c.152 2.1.222 4.207.25 6.313l.078 3.488c-.35 3.416-1.015 4.733-3.328 7.199v-2l-2.703-.367-3.547-.508-3.516-.492C136.03 93.615 136.03 93.615 134 92l-1-6-1 17h2l-1-5 3 1-.25 2.25c.25 2.75.25 2.75 2.25 4.469 2.799 3.192 2.405 5.36 2.25 9.531l-.11 3.828L140 122l-2-1c-.1-1.915-.13-3.833-.125-5.75-.332-5.708-.332-5.708-2.715-8.086-2.223-1.289-2.223-1.289-4.445-2.297L129 104v-2h2l-1-18-7.625-3.812L108 73v9l-7-1v2l-8-1-1 2h-3z" id="svg-layer-4" style="pointer-events: all;"></path><path fill="#C3D2DF" d="m86 123 2.184 1.258c7.97 4.574 15.98 9.075 24.004 13.555 8.554 4.777 17.074 9.607 25.535 14.548q2.085 1.216 4.18 2.413c1.49.872 2.96 1.78 4.413 2.714l2.34 1.446 2.088 1.341c3.316 1.066 5.102.081 8.256-1.275a137 137 0 0 0 5.902-3.238l3.414-1.967 3.621-2.107q1.875-1.084 3.75-2.164 2.863-1.65 5.725-3.303c6.005-3.47 12.044-6.881 18.088-10.284 7.538-4.25 15.052-8.532 22.5-12.937l7 5c-4.778 4.187-10.205 7.16-15.687 10.313l-3.187 1.844Q205.066 143.084 200 146l-10.016 5.786q-3.284 1.894-6.573 3.78c-5.07 2.907-10.114 5.843-15.099 8.895l-2.639 1.595q-2.415 1.463-4.801 2.972l-2.142 1.288-1.83 1.14c-3.526 1.01-6.29-1.14-9.382-2.746l-2.631-1.476-2.996-1.676-3.203-1.808-3.347-1.882C117.05 151.548 98.974 140.863 81 130c.742-3.781.742-3.781 3.063-5.75z" id="svg-layer-5" style="pointer-events: all;"></path><path fill="#2C373E" d="M54 181c.844 1.906.844 1.906 1 4-1.937 3.25-1.937 3.25-4 6l-1.906-.656c-12.59-4.096-12.59-4.096-19.094-.844l-2 1.5c.266 1.906.266 1.906 1 4 1.61.906 1.61.906 3.75 1.5l2.438.727q3.06.84 6.124 1.671C52.34 202.031 52.34 202.031 56 207c1.738 3.476 1.455 7.199 1 11-2.389 4.87-5.333 7.32-10 10-8.815 2.938-20.785 2.02-29.152-1.832C16 225 16 225 13 222l5-8 4.188 1.938C29.477 219.156 36.146 219.904 44 218c.313-2.312.313-2.312 0-5-4.851-3.652-10.505-4.487-16.309-5.84-5.032-1.581-8.573-3.573-11.628-7.91-1.35-4.13-1.28-7.1-.063-11.25 2.595-4.912 5.36-7.787 10.676-9.559 8.84-1.678 19.218-1.423 27.324 2.559M250 190h13l1.934 4.559 2.503 5.879 1.276 3.01 1.22 2.86 1.127 2.65C272 211 272 211 273 212l.81-1.912q1.811-4.264 3.627-8.525l1.276-3.01 1.22-2.862 1.127-2.65C282 191 282 191 283 190c2.02-.072 4.042-.084 6.063-.062l3.347.027L295 190l-1.906 4.582-1.244 2.989q-1.359 3.263-2.722 6.524a1624 1624 0 0 0-6.398 15.483l-1.05 2.563a535 535 0 0 0-1.903 4.704c-2.486 6.027-5.283 12.276-11.464 15.155-5.946 1.824-11.92 1.197-17.438-1.562L249 239l4-8 2.117.29c.91.11 1.82.22 2.758.335l2.742.352L263 232l2-2c-.203-6.587-2.316-11.49-5.25-17.312l-2.45-5.016-1.196-2.424a372 372 0 0 1-4.166-8.81l-1.16-2.504C250 192 250 192 250 190M124 192c4.356 3.892 8.057 8.108 9 14 .18 7.094-1.313 12.588-6 18-7.045 5.495-13.324 5.587-22 5-5.715-1.359-10.4-4.713-13.75-9.5-2.517-5.033-3.097-9.993-1.754-15.555 2.229-6.673 6.23-10.728 12.504-13.945 7.14-2.164 15.564-2.01 22 2m-22 11c-1.62 3.24-1.565 6.498-1 10 1.34 2.807 2.547 3.86 5 6 4.369 1.43 6.172 1.406 10.313-.625 2.905-2.568 4.012-3.58 4.687-7.375-.366-4.148-1.018-7.753-3.625-11.062-6.219-2.455-10.772-1.68-15.375 3.062M199 192c3.41 2.945 6.24 5.833 8 10v10h-29c3.49 5.817 3.49 5.817 7 7 5.323.658 10.023.042 15-2l4 5c-1.035 3.001-1.898 3.938-4.656 5.613-6.592 2.734-14.95 2.446-21.781.387-4.584-2.054-7.742-5.945-10.563-10-1.832-5.497-2.177-11.966-.059-17.426 2.979-4.957 6.462-8.366 11.746-10.824 7.286-1.65 13.698-1.511 20.313 2.25m-21 10v4h18c-2.476-6.19-2.476-6.19-6-8-5.396-.687-8.28-.059-12 4" id="svg-layer-6" style="pointer-events: all;"></path><path fill="#254367" d="M127 24v3h2l-1 5h-2q.172 2.72.375 5.438l.21 3.058c.07.413.07.413.415 2.504l2 1v5h-2v11h2v5c-4.943-.54-8.403-2.058-12.719-4.492l-1.881-1.05a1029 1029 0 0 1-5.9-3.333 3983 3983 0 0 0-5.9-3.311q-2.679-1.506-5.352-3.02C94 48 94 48 90.643 46.452 88 45 88 45 87 42l9.063-5.25 2.568-1.488q2.51-1.454 5.023-2.903 2.215-1.282 4.417-2.589c3.73-2.197 6.64-3.198 10.929-3.77l2.125-1.062C123 24 123 24 127 24" id="svg-layer-7" style="pointer-events: all;"></path><path fill="#6EAFD6" d="M170 14a80.5 80.5 0 0 1 9.773 4.504l2.728 1.482 2.874 1.576 2.966 1.622a514 514 0 0 1 20.499 11.91c3.48 2.1 7.019 4.051 10.62 5.933C221 42 221 42 222 44l-3.072 1.27c-3.719 1.595-7.239 3.455-10.78 5.417l-1.884 1.042q-1.955 1.082-3.908 2.168-2.972 1.654-5.95 3.298c-9.803 5.43-9.803 5.43-13.193 7.535C181 66 181 66 179 66v-2l1.938-.687C183 62 183 62 183.75 59.375L184 57h-2V44h2v-9h-2l-.078-2.266c-.464-8.046-.464-8.046-2.547-11.172-3.058-2.011-6.15-3.826-9.375-5.562z" id="svg-layer-8" style="pointer-events: all;"></path><path fill="#2C373E" d="M65 181h11v9l10 1v8l-9 1q-.04 3.656-.062 7.313l-.026 2.091c-.015 3.144.086 5.59 1.088 8.596l3.375.375C85 219 85 219 87 221c.398 1.988.738 3.99 1 6-4.783 2.807-9.6 2.649-15 2-3.91-1.99-5.577-3.365-8-7-.319-2.36-.319-2.36-.414-5.105l-.117-2.979-.094-3.103-.117-3.14Q64.117 203.838 64 200l-6-1v-9h7z" id="svg-layer-9" style="pointer-events: all;"></path><path fill="#2C3941" d="M164 190v10l-6.738 1.27c-2.533.817-3.592 1.69-5.262 3.73-1.203 2.405-1.203 4.104-1.316 6.79l-.127 2.85-.12 2.985-.13 3.008q-.159 3.683-.307 7.367h-12v-38h12l1 3 1.75-1.437c3.995-2.775 6.584-2.73 11.25-1.563" id="svg-layer-10" style="pointer-events: all;"></path><path fill="#2C363C" d="M234 176h11v52h-11zM214 176h11v52h-11z" id="svg-layer-11" style="pointer-events: all;"></path><path fill="#305C83" d="M102 82c2.438.688 2.438.688 5 2 .813 2.625.813 2.625 1 5h-2v2l2.191.836c4.81 1.993 9.27 4.623 13.809 7.164l1.84 1.028q2.865 1.606 5.722 3.222l1.842 1.034c2.483 1.413 4.566 2.686 6.596 4.716.195 2.82.195 2.82.125 6.125l-.055 3.32L138 121c-3.77-1.417-7.204-3.14-10.71-5.117l-3.274-1.84-3.391-1.918-3.367-1.895c-5.43-3.057-10.852-6.13-16.258-9.23V88l3-1-2-1z" id="svg-layer-12" style="pointer-events: all;"></path><path fill="#84BEDE" d="m132 85 2 1c.625 3.063.625 3.063 1 6 4.547.996 9.038 1.372 13.672 1.719C151 94 151 94 152 95h1v32l-7-3c-2.434-.293-2.434-.293-4.437-.187L138 124l1-3c.17-2.142.266-4.29.313-6.437l.113-3.434c-.513-3.766-1.646-4.676-4.426-7.129-.25-2.75-.25-2.75 0-5l-2-1 1 5h-2z" id="svg-layer-13" style="pointer-events: all;"></path><path fill="#86C1E0" d="M108 73h2v17h-1v-5h-4c-1.75-1.5-1.75-1.5-3-3v4l3 1v1h-5c-.081 1.937-.14 3.875-.187 5.813l-.106 3.269C100 100 100 100 101.344 101.738L103 103c2.688 2.375 2.688 2.375 5 5 .145 2.664.145 2.664 0 5-2.795-.227-5.584-.48-8.375-.75l-2.406-.187-2.305-.235-2.126-.19C91 111 91 111 89.768 109.288c-.906-2.698-.995-4.865-.963-7.71l.02-3.105.05-3.223.027-3.27q.036-3.99.098-7.98h2l1-2 9 1v-2h6z" id="svg-layer-14" style="pointer-events: all;"></path><path fill="#305C83" d="M110 73c18.597 9.194 18.597 9.194 20 12 .072 2.718.093 5.409.063 8.125l-.014 2.285q-.02 2.795-.049 5.59c-4.914-1.436-9.004-3.543-13.375-6.125L110 91z" id="svg-layer-15" style="pointer-events: all;"></path><path fill="#9DD0E9" d="m194 77 1 4c2.02-.602 4.021-1.273 6-2l1-2c1.938.313 1.938.313 4 1 1 3 1 3 .438 5.563L206 86l2 2h3c1.125 4.75 1.125 4.75 0 7-3.375-.547-5.082-1.055-8-3a140 140 0 0 0-4-1l-1-1c-7.71-.436-7.71-.436-11 2a179 179 0 0 0-2 4c-1.812 1.875-1.812 1.875-4 3-2.687-.687-2.687-.687-5-2l-1-2a101 101 0 0 1 3-6l6 1v-2l2-1c.838-1.997 1.466-4.026 2.121-6.09C189.378 78.177 190.956 77 194 77" id="svg-layer-16" style="pointer-events: all;"></path><path fill="#F3F6F9" d="M115 199c3.61 2.535 4.769 4.205 6 8.438 0 4.152-.669 6.143-3 9.562-3.001 2.584-4.52 2.991-8.5 3.063-3.573-1.085-5.408-2.208-7.617-5.25-1.703-3.497-1.434-5.956-.883-9.813 3.63-5.686 7.321-7.113 14-6" id="svg-layer-17" style="pointer-events: all;"></path><path fill="#6EAFD6" d="m198 106 2 3 2-2v2c3-1 3-1 5-3-.654 3.53-1.729 6.198-4 9-3.687.813-3.687.813-7 1l-.625 3.875c-.531 2.21-.531 2.21-1.375 4.125-3.125 1.5-3.125 1.5-6 2l-1-3c-4.75.75-4.75.75-7 3-2.125-.375-2.125-.375-4-1l1-8-5-2v-6h1v5h6v-2l1.625.438L183 113l2.938.75c3.827.312 5.076-.392 8.062-2.75 2.313-2.687 2.313-2.687 4-5" id="svg-layer-18" style="pointer-events: all;"></path><path fill="#264469" d="M196 94c1 1 1 1 1.313 4.688-.064 4.436-1.344 6.942-4.313 10.312-2.75 1.375-2.75 1.375-5 2-2.062-1.562-2.062-1.562-4-4-.08-4.336.756-7.055 3.438-10.375 3.26-3.34 4.214-4.028 8.562-2.625" id="svg-layer-19" style="pointer-events: all;"></path><path fill="#2B5278" d="M86 53c2 2 2 2 2.238 4.757l-.014 3.557v1.962q.001 2.11-.01 4.221-.013 3.341.005 6.683c.028 6.334.04 12.668.011 19.003-.017 3.873-.004 7.746.026 11.62q.01 2.213-.014 4.427c-.022 2.067-.007 4.13.017 6.197l-.005 3.562C89 122 89 122 92.046 124.41L95 126l-2 2c-5.875-3.875-5.875-3.875-7-5-.094-2.178-.117-4.36-.114-6.54v-2.069c0-2.267.009-4.534.016-6.801l.005-4.704q.006-6.203.024-12.404.014-6.324.02-12.648Q85.967 65.417 86 53" id="svg-layer-20" style="pointer-events: all;"></path><path fill="#2C5379" d="M94 127c4.085.6 7.069 1.937 10.656 3.957l3.32 1.856 3.524 2 3.626 2.036c3.63 2.04 7.253 4.094 10.874 6.151l3.205 1.82a3575 3575 0 0 1 15.684 8.967A3627 3627 0 0 0 154 159l-3 2a2444 2444 0 0 1-39-22l-2.568-1.474q-3.595-2.068-7.182-4.151l-2.186-1.254c-4.949-2.89-4.949-2.89-6.064-5.121" id="svg-layer-21" style="pointer-events: all;"></path><path fill="#2A4F74" d="M108 106c15.745 8.262 15.745 8.262 23 13-2.386 1.892-4.072 3.024-7 4-7.472-2.958-12.477-7.839-16-15z" id="svg-layer-22" style="pointer-events: all;"></path><path fill="#7BB8DB" d="M100 88h1v13l5 2q2.547 1.302 5.055 2.68l2.863 1.566 2.957 1.629 2.934 1.605A810 810 0 0 1 135 119c-.227 1.84-.227 1.84-1 4-1.96 1.379-1.96 1.379-4.375 2.563-3.054 1.517-5.336 2.89-7.625 5.437l-2-1a271 271 0 0 1 2.813-3.5l1.582-1.969C126 123 126 123 129 123l1-4c-3.45-2.034-6.912-4.05-10.375-6.062l-2.984-1.76c-.941-.545-1.882-1.09-2.852-1.65l-2.634-1.54L109 107l-2 1-4-4-2.25-1.687C98.091 98.799 98.521 95.263 99 91z" id="svg-layer-23" style="pointer-events: all;"></path><path fill="#EDF1F5" d="M190 198c4.019 2.446 4.836 3.344 6 8h-18c1-5 1-5 2.625-6.812 3.359-1.68 5.665-1.644 9.375-1.188" id="svg-layer-24" style="pointer-events: all;"></path><path fill="#7CB7D9" d="M197 91c2.384 2.384 2.296 2.994 2.313 6.25-.144 5.595-1.638 9.12-5.688 13.063-2.7 1.736-4.428 2.519-7.625 2.687-3-2-3-2-3.824-4.7-.21-3.927.587-6.458 2.012-10.112l1.292-3.458C187 92 187 92 188.98 91.125c2.713-.168 5.303-.302 8.02-.125m-10 6c-1.882 3.45-3.025 5.864-2.937 9.813C185 109 185 109 186.75 110.5c2.25.5 2.25.5 4.813-.562 3.243-2.579 5.167-4.743 5.687-8.97.063-2.156.063-2.156-.25-5.968l-2-2c-4.046 0-5.128 1.2-8 4" id="svg-layer-25" style="pointer-events: all;"></path><path fill="#86C0E0" d="M204.824 91.777 210 95l-.875 1.574c-3.687 6.927-3.687 6.927-3.125 11.426l-6 2-1-1c.091-2.494.238-4.952.438-7.437.562-7.48.562-7.48.562-9.563 3-1 3-1 4.824-.223" id="svg-layer-26" style="pointer-events: all;"></path><path fill="#2C547A" d="M191 89c3.438-.5 3.438-.5 7 0 2.547 2.711 2.953 4.643 3.438 8.313-.703 5.922-3.096 9.983-6.75 14.624-3.345 2.568-5.49 3.063-9.688 3.063-2.437-.875-2.437-.875-4-3-1.304-6.63.701-11.33 4-17l1 2c-.594 1.734-.594 1.734-1.5 3.75-1.523 3.776-1.6 6.251-.5 10.25 2.125.75 2.125.75 5 1 4.857-2.429 7.253-4.857 9-10 .271-3.024.33-5.98 0-9-1-1-1-1-2.848-1.098L189 92z" id="svg-layer-27" style="pointer-events: all;"></path><path fill="#84BFDF" d="m176 97 2.313.5C181 98 181 98 184 98l-.937 1.938c-1.382 3.982-1.717 7.879-2.063 12.062h-2v2h-6c-.187-2.812-.187-2.812 0-6q1.47-1.53 3-3c1.315-5.37 1.315-5.37 0-8" id="svg-layer-28" style="pointer-events: all;"></path><path fill="#305C83" d="M176 88h2c-.523 2.763-1.109 5.326-2 8l1.063 1.813c.937 2.187.937 2.187.25 5.25-1.233 2.757-2.199 3.915-4.313 5.937-.687 2.188-.687 2.188-1 4h-3c-.187-2.812-.187-2.812 0-6l1.516-1.434C172 104 172 104 172.152 101.984l-.214-2.234C171.73 94.703 173.19 92.128 176 88" id="svg-layer-29" style="pointer-events: all;"></path><path fill="#89C3E1" d="m129 83 2 1v18c-4 1-4 1-6.953-.512l-3.297-2.175c-4.796-3.103-9.58-5.88-14.75-8.313v-2h2l1-4 .22 2.32c.78 2.68.78 2.68 2.73 4.257l2.523 1.318 2.724 1.455 2.865 1.463 2.877 1.521A739 739 0 0 0 130 101z" id="svg-layer-30" style="pointer-events: all;"></path></svg>
                </span>
                        <div class="spbwc-about-intro__text">
                            <div class="spbwc-about-title">
                                <?php esc_html_e( 'Storelly Product Builder', 'storelly-product-builder-for-woocommerce' ); ?>
                                <span class="spbwc-about-version">v<?php echo esc_html( SPBWC_PB_VERSION ); ?></span>
                            </div>
                            <p class="spbwc-about-desc"><?php esc_html_e( 'Storelly Product Builder for WooCommerce helps merchants create advanced printing options and product builder workflows — pricing options, visual builder, quotes and custom orders, all WooCommerce-native.', 'storelly-product-builder-for-woocommerce' ); ?></p>
                            <div class="spbwc-about-btns">
                                <a class="spbwc-cta-btn spbwc-cta-btn--solid" href="https://storelly.com/product-builder" target="_blank" rel="noopener">
                                    <span class="dashicons dashicons-admin-home" aria-hidden="true"></span>
                                    <?php esc_html_e( 'Visit website', 'storelly-product-builder-for-woocommerce' ); ?>
                                </a>
                                <a class="spbwc-cta-btn spbwc-cta-btn--ghost" href="https://wordpress.org/support/plugin/storelly-product-builder-for-woocommerce/reviews/#new-post" target="_blank" rel="noopener">
                                    <span class="dashicons dashicons-star-filled" aria-hidden="true"></span>
                                    <?php esc_html_e( 'Leave a review', 'storelly-product-builder-for-woocommerce' ); ?>
                                </a>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Environment quick-facts -->
                <div class="spbwc-stat-grid spbwc-about-facts">
                    <?php foreach ( $facts as $fact ) : ?>
                        <div class="spbwc-stat-card spbwc-stat-card--brand">
                            <span class="spbwc-stat-card__label"><?php echo esc_html( $fact['label'] ); ?></span>
                            <div class="spbwc-stat-card__value spbwc-about-facts__value"><?php echo esc_html( $fact['value'] ); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Resources / help -->
                <section class="spbwc-help-section">
                    <div class="spbwc-help-section__body">
                        <h2 class="spbwc-help-section__title">
                            <span class="dashicons dashicons-sos" aria-hidden="true"></span>
                            <?php esc_html_e( 'Need a hand?', 'storelly-product-builder-for-woocommerce' ); ?>
                        </h2>
                        <p class="spbwc-help-section__text"><?php esc_html_e( 'Re-run the setup wizard, check your environment, or reach the support team.', 'storelly-product-builder-for-woocommerce' ); ?></p>
                    </div>
                    <div class="spbwc-help-section__links">
                        <a class="spbwc-cta-btn spbwc-cta-btn--ghost" href="<?php echo esc_url( $setup_url ); ?>">
                            <span class="dashicons dashicons-admin-tools" aria-hidden="true"></span>
                            <?php esc_html_e( 'Setup Wizard', 'storelly-product-builder-for-woocommerce' ); ?>
                        </a>
                        <a class="spbwc-cta-btn spbwc-cta-btn--ghost" href="<?php echo esc_url( $sys_url ); ?>">
                            <span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
                            <?php esc_html_e( 'System Information', 'storelly-product-builder-for-woocommerce' ); ?>
                        </a>
                        <a class="spbwc-cta-btn" href="https://storelly.com/support" target="_blank" rel="noopener">
                            <span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
                            <?php esc_html_e( 'Contact support', 'storelly-product-builder-for-woocommerce' ); ?>
                        </a>
                    </div>
                </section>
            </div>
            <?php
        }
        /** Transient holding the Custom Orders menu badge count. */
        const CUSTOM_ORDER_COUNT_KEY = 'spbwc_custom_orders_to_fulfil';

        /**
         * Orders in "processing" (paid, not yet shipped) that contain at least one
         * builder line item. Runs on every admin page for the menu badge, so it is
         * cached for 10 minutes and dropped whenever an order changes status.
         *
         * @return int
         */
        public static function count_custom_orders_to_fulfil() {
            $cached = get_transient( self::CUSTOM_ORDER_COUNT_KEY );
            if ( false !== $cached ) {
                return (int) $cached;
            }
            $count = 0;
            if ( function_exists( 'wc_get_orders' ) ) {
                $ids = wc_get_orders( array( 'status' => array( 'processing' ), 'return' => 'ids', 'limit' => 500 ) );
                if ( ! empty( $ids ) ) {
                    global $wpdb; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Global variable $wpdb.
                    $ids          = array_map( 'absint', $ids );
                    $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
                    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Cached in a transient above; table names from $wpdb, ids via placeholders.
                    $count = (int) $wpdb->get_var(
                        $wpdb->prepare(
                            "SELECT COUNT(DISTINCT oi.order_id)
                            FROM {$wpdb->prefix}woocommerce_order_items oi
                            INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim ON oi.order_item_id = oim.order_item_id
                            WHERE oim.meta_key = '_pcpb_option_price'
                            AND oi.order_item_type = 'line_item'
                            AND oi.order_id IN ({$placeholders})",
                            $ids
                        )
                    );
                    // phpcs:enable
                }
            }
            set_transient( self::CUSTOM_ORDER_COUNT_KEY, $count, 10 * MINUTE_IN_SECONDS );
            return $count;
        }

        /** Drop the cached Custom Orders badge count. */
        public static function flush_custom_order_count() {
            delete_transient( self::CUSTOM_ORDER_COUNT_KEY );
        }

        public function spbwc_orders_manager() {
            if ( ! current_user_can( 'spbwc_manage_product_builder' ) ) {
                wp_die( esc_html__( 'You do not have permission to access this page.', 'storelly-product-builder-for-woocommerce' ) );
            }

            // Native Custom Order detail workspace (?view={id}).
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view router; capability checked above + in render().
            $spbwc_view_id = isset( $_GET['view'] ) ? absint( wp_unslash( $_GET['view'] ) ) : 0;
            if ( $spbwc_view_id && class_exists( 'SPBWC_Custom_Order_Detail' ) ) {
                SPBWC_Custom_Order_Detail::render( $spbwc_view_id );
                return;
            }

            global $wpdb; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Global variable $wpdb.

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only listing filters.
            $search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination value.
            $paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
            $per_page = 20;
            $offset   = ( $paged - 1 ) * $per_page;

            $order_items_table = $wpdb->prefix . 'woocommerce_order_items';
            $order_itemmeta_table = $wpdb->prefix . 'woocommerce_order_itemmeta';
            $posts_table = $wpdb->posts;

            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Read-only admin listing; interpolated table names are trusted $wpdb properties, all user values bound via prepare().
            // HPOS-safe: query design line items directly (woocommerce_order_items /
            // _itemmeta exist regardless of order storage). The previous wp_posts JOIN
            // returned 0 rows once HPOS moved orders out of wp_posts. order_item_type
            // restricts to real line items (no shipping/fee/refund rows).
            $total_orders = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(DISTINCT oi.order_id)
                    FROM {$order_items_table} oi
                    INNER JOIN {$order_itemmeta_table} oim ON oi.order_item_id = oim.order_item_id
                    WHERE oim.meta_key = %s
                    AND oi.order_item_type = 'line_item'
                    AND (%s = '' OR CAST(oi.order_id AS CHAR) LIKE %s)",
                    '_pcpb_option_price',
                    $search,
                    '%' . $wpdb->esc_like( $search ) . '%'
                )
            );

            $order_ids = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT DISTINCT oi.order_id
                    FROM {$order_items_table} oi
                    INNER JOIN {$order_itemmeta_table} oim ON oi.order_item_id = oim.order_item_id
                    WHERE oim.meta_key = %s
                    AND oi.order_item_type = 'line_item'
                    AND (%s = '' OR CAST(oi.order_id AS CHAR) LIKE %s)
                    ORDER BY oi.order_id DESC
                    LIMIT %d OFFSET %d",
                    '_pcpb_option_price',
                    $search,
                    '%' . $wpdb->esc_like( $search ) . '%',
                    $per_page,
                    $offset
                )
            );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            ?>
            <div class="wrap">
                <header class="spbwc-page-hero">
                    <div class="spbwc-page-hero__grid">
                        <div class="spbwc-page-hero__body">
                            <div class="spbwc-page-hero__eyebrow">
                                <span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span>
                                <?php esc_html_e( 'Storelly Product Builder', 'storelly-product-builder-for-woocommerce' ); ?>
                            </div>
                            <h1 class="spbwc-page-hero__title">
                                <span class="dashicons dashicons-cart" aria-hidden="true"></span>
                                <?php esc_html_e( 'Orders', 'storelly-product-builder-for-woocommerce' ); ?>
                            </h1>
                            <p class="spbwc-page-hero__subtitle">
                                <?php esc_html_e( 'Manage custom orders that contain pricing options.', 'storelly-product-builder-for-woocommerce' ); ?>
                            </p>
                        </div>
                        <?php
                        // Self-serve sample CTA: install when none yet (and real orders
                        // exist), or remove when the sample is installed — the whole
                        // loop lives on this screen, not only the Setup Wizard.
                        if ( class_exists( 'SPBWC_Custom_Order_Sample' ) ) {
                            $spbwc_co_cta = SPBWC_Custom_Order_Sample::exists()
                                ? SPBWC_Custom_Order_Sample::remove_cta_html( 'hero' )
                                : ( $total_orders > 0 ? SPBWC_Custom_Order_Sample::install_cta_html( 'hero' ) : '' );
                            if ( '' !== $spbwc_co_cta ) {
                                echo '<div class="spbwc-page-hero__actions">' . $spbwc_co_cta . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CTA built with esc_*/wp_nonce_field inside the helper.
                            }
                        }
                        ?>
                    </div>
                </header>
                <?php // Anchor so WP admin notices land below the hero, not on it. ?>
                <hr class="wp-header-end" />

                <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flash flag after a nonce-gated admin-post action. ?>
                <?php if ( isset( $_GET['spbwc_co_removed'] ) ) : ?>
                    <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Sample custom order removed.', 'storelly-product-builder-for-woocommerce' ); ?></p></div>
                <?php endif; ?>

                <div class="spbwc-block">
                    <!-- Toolbar: search + count -->
                    <form method="get" class="spbwc-list-toolbar" role="search">
                        <input type="hidden" name="page" value="<?php echo esc_attr( SPBWC_PB_ORDERS_SLUG ); ?>" />
                        <div class="spbwc-search-bar">
                            <span class="spbwc-search-bar__icon" aria-hidden="true">
                                <span class="dashicons dashicons-search"></span>
                            </span>
                            <input class="spbwc-search-bar__input" type="search" name="s"
                                value="<?php echo esc_attr( $search ); ?>"
                                placeholder="<?php esc_attr_e( 'Search by order ID…', 'storelly-product-builder-for-woocommerce' ); ?>" />
                            <button class="spbwc-search-bar__btn" type="submit">
                                <?php esc_html_e( 'Search', 'storelly-product-builder-for-woocommerce' ); ?>
                            </button>
                        </div>
                        <?php if ( $total_orders > 0 ) : ?>
                            <span class="spbwc-list-count">
                                <?php
                                echo esc_html(
                                    sprintf(
                                        /* translators: %d: number of orders */
                                        _n( '%d order', '%d orders', $total_orders, 'storelly-product-builder-for-woocommerce' ),
                                        $total_orders
                                    )
                                );
                                ?>
                            </span>
                        <?php endif; ?>
                    </form>

                    <!-- Data table -->
                    <div class="spbwc-block__body--flush">
                        <table class="spbwc-admin-table">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e( 'Design', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                    <th><?php esc_html_e( 'Order', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                    <th><?php esc_html_e( 'Date', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                    <th><?php esc_html_e( 'Status', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                    <th><?php esc_html_e( 'PDF', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                    <th><?php esc_html_e( 'Customer', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                    <th><?php esc_html_e( 'Total', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                    <th><?php esc_html_e( 'Actions', 'storelly-product-builder-for-woocommerce' ); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ( ! empty( $order_ids ) ) : ?>
                                    <?php foreach ( $order_ids as $order_id ) : ?>
                                        <?php $order = wc_get_order( absint( $order_id ) ); ?>
                                        <?php if ( ! $order ) { continue; } ?>
                                        <?php
                                        $o_status = $order->get_status();
                                        if ( in_array( $o_status, array( 'completed', 'processing' ), true ) ) {
                                            $pill_mod = 'ok';
                                        } elseif ( in_array( $o_status, array( 'cancelled', 'failed', 'refunded' ), true ) ) {
                                            $pill_mod = 'off';
                                        } elseif ( in_array( $o_status, array( 'pending', 'on-hold' ), true ) ) {
                                            $pill_mod = 'warn';
                                        } else {
                                            $pill_mod = 'neutral';
                                        }
                                        $customer_name = trim( $order->get_formatted_billing_full_name() );

                                        // Design thumbnail + aggregate PDF status across the order's design items.
                                        $spbwc_thumb = '';
                                        $spbwc_has_done = false; $spbwc_has_failed = false; $spbwc_has_pending = false; $spbwc_has_design = false;
                                        foreach ( $order->get_items() as $spbwc_oi ) {
                                            $spbwc_f = is_callable( array( $spbwc_oi, 'get_meta' ) ) ? (string) $spbwc_oi->get_meta( '_pcpb_folder' ) : '';
                                            if ( '' === $spbwc_f ) { continue; }
                                            $spbwc_has_design = true;
                                            if ( '' === $spbwc_thumb ) {
                                                $spbwc_imgs = SPBWC_Storelly_IO::spbwc_get_list_images( SPBWC_PB_CUSTOMER_DIR . '/' . $spbwc_f . '/preview', 1 );
                                                if ( ! empty( $spbwc_imgs ) ) { sort( $spbwc_imgs ); $spbwc_thumb = SPBWC_Storelly_IO::spbwc_convert_path_to_url( $spbwc_imgs[0] ); }
                                            }
                                            $spbwc_ps = (string) $spbwc_oi->get_meta( '_pcpb_pdf_status' );
                                            if ( 'done' === $spbwc_ps ) { $spbwc_has_done = true; }
                                            elseif ( 'failed' === $spbwc_ps ) { $spbwc_has_failed = true; }
                                            elseif ( '' !== $spbwc_ps ) { $spbwc_has_pending = true; }
                                        }
                                        ?>
                                        <tr>
                                            <td>
                                                <?php if ( '' !== $spbwc_thumb ) : ?>
                                                    <img class="spbwc-co-thumb" src="<?php echo esc_url( $spbwc_thumb ); /* nosemgrep: echoed-request -- escaped with esc_url() */ ?>" alt="" loading="lazy" />
                                                <?php else : ?>
                                                    <span class="spbwc-co-thumb spbwc-co-thumb--empty"><span class="dashicons dashicons-format-image" aria-hidden="true"></span></span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="spbwc-admin-table__id">
                                                <strong>#<?php echo esc_html( (string) $order->get_id() ); ?></strong>
                                                <?php if ( '1' === (string) $order->get_meta( '_spbwc_is_sample' ) ) : ?>
                                                    <span class="spbwc-pill spbwc-pill--neutral spbwc-co-sample-tag"><?php esc_html_e( 'Sample', 'storelly-product-builder-for-woocommerce' ); ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="spbwc-admin-table__muted">
                                                <?php echo esc_html( wc_format_datetime( $order->get_date_created() ) ); ?>
                                            </td>
                                            <td>
                                                <span class="spbwc-pill spbwc-pill--<?php echo esc_attr( $pill_mod ); ?>">
                                                    <?php echo esc_html( wc_get_order_status_name( $o_status ) ); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php
                                                if ( $spbwc_has_failed ) {
                                                    echo '<span class="spbwc-pill spbwc-pill--off">' . esc_html__( 'Failed', 'storelly-product-builder-for-woocommerce' ) . '</span>';
                                                } elseif ( $spbwc_has_done && ! $spbwc_has_pending ) {
                                                    echo '<span class="spbwc-pill spbwc-pill--ok">' . esc_html__( 'Ready', 'storelly-product-builder-for-woocommerce' ) . '</span>';
                                                } elseif ( $spbwc_has_done || $spbwc_has_pending ) {
                                                    echo '<span class="spbwc-pill spbwc-pill--warn">' . esc_html__( 'Partial', 'storelly-product-builder-for-woocommerce' ) . '</span>';
                                                } else {
                                                    echo '<span class="spbwc-admin-table__muted">—</span>';
                                                }
                                                ?>
                                            </td>
                                            <td><?php echo esc_html( $customer_name ? $customer_name : __( 'Guest', 'storelly-product-builder-for-woocommerce' ) ); ?></td>
                                            <td><?php echo wp_kses_post( $order->get_formatted_order_total() ); /* nosemgrep: echoed-request -- escaped with wp_kses_post() */ ?></td>
                                            <td>
                                                <a class="spbwc-cta-btn spbwc-cta-btn--ghost spbwc-cta-btn--sm"
                                                   href="<?php echo esc_url( SPBWC_Custom_Order_Detail::url( $order->get_id() ) ); /* nosemgrep: echoed-request -- escaped with esc_url() */ ?>">
                                                    <?php esc_html_e( 'View', 'storelly-product-builder-for-woocommerce' ); ?>
                                                    <span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else : ?>
                                    <tr>
                                        <td colspan="8" style="padding:0;border:0;">
                                            <div class="spbwc-empty-state">
                                                <div class="spbwc-empty-state__icon">
                                                    <span class="dashicons dashicons-cart" aria-hidden="true"></span>
                                                </div>
                                                <p class="spbwc-empty-state__title">
                                                    <?php esc_html_e( 'No orders found', 'storelly-product-builder-for-woocommerce' ); ?>
                                                </p>
                                                <p class="spbwc-empty-state__text">
                                                    <?php
                                                    if ( $search ) {
                                                        esc_html_e( 'No orders match your search. Try a different order ID.', 'storelly-product-builder-for-woocommerce' );
                                                    } else {
                                                        esc_html_e( 'Orders with custom pricing options will appear here. New here? Install a sample to explore the workspace.', 'storelly-product-builder-for-woocommerce' );
                                                    }
                                                    ?>
                                                </p>
                                                <?php
                                                if ( ! $search && class_exists( 'SPBWC_Custom_Order_Sample' ) ) {
                                                    echo SPBWC_Custom_Order_Sample::install_cta_html( 'empty' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper output is fully escaped.
                                                }
                                                ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination -->
                    <?php
                    $total_pages = (int) ceil( $total_orders / $per_page );
                    if ( $total_pages > 1 ) :
                    ?>
                    <div class="spbwc-admin-pagination">
                        <?php
                        echo wp_kses_post( // nosemgrep: echoed-request -- escaped with wp_kses_post()
                            paginate_links(
                                array(
                                    'base'      => add_query_arg(
                                        array(
                                            'page'  => SPBWC_PB_ORDERS_SLUG,
                                            's'     => rawurlencode( $search ),
                                            'paged' => '%#%',
                                        ),
                                        admin_url( 'admin.php' )
                                    ),
                                    'format'    => '',
                                    'prev_text' => '&laquo;',
                                    'next_text' => '&raquo;',
                                    'total'     => $total_pages,
                                    'current'   => $paged,
                                )
                            )
                        );
                        ?>
                    </div>
                    <?php endif; ?>
                </div><!-- .spbwc-block -->
            </div>
            <?php
        }
        public function spbwc_unpublish_option($id) { 
            global $wpdb; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Global variable $wpdb.
            $option_id   = absint($id);
            $option      = $this->spbwc_get_option($option_id);
            $product_ids = $this->spbwc_extract_product_ids_from_option($option);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; caches/transients are flushed below.
            $result = $wpdb->update(
                $wpdb->prefix . 'storelly_product_builder_options',
                array('published' => 0),
                array('id' => $option_id),
                array('%d'),
                array('%d')
            ); 
            if (false !== $result) {
                $this->spbwc_flush_option_caches($option_id, $product_ids);
            }
        }
        /**
         * Permanently delete a pricing option (hard delete).
         *
         * Removes the row from the options table and flushes the option +
         * product caches so any product/category that referenced it stops
         * rendering the builder immediately. Returns true on a real delete.
         */
        public function spbwc_delete_option($id) {
            global $wpdb; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Global variable $wpdb.
            $option_id = absint($id);
            if (0 === $option_id) {
                return false;
            }
            // Resolve referenced products BEFORE deleting so we can flush their caches.
            $option      = $this->spbwc_get_option($option_id);
            $product_ids = $this->spbwc_extract_product_ids_from_option($option);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete; caches/transients are flushed below.
            $result = $wpdb->delete(
                $wpdb->prefix . 'storelly_product_builder_options',
                array('id' => $option_id),
                array('%d')
            );
            $this->spbwc_flush_option_caches($option_id, $product_ids);
            return ( false !== $result && $result > 0 );
        }
        public function spbwc_get_option($id) {
            $option_id = absint($id);
            if (0 === $option_id) {
                return false;
            }
            $cache_key = $this->spbwc_cache_key_option($option_id);
            $cached    = wp_cache_get($cache_key, self::CACHE_GROUP);
            if (false !== $cached) {
                return !empty($cached) ? $cached : false;
            }
            global $wpdb; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Global variable $wpdb.
            $table_name = $wpdb->prefix . 'storelly_product_builder_options';
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Table name built from $wpdb->prefix; values are parameterized below.
            $option = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table_name} WHERE `id` = %d LIMIT 1", $option_id ), ARRAY_A );
            if (!is_array($option)) {
                $option = array();
            }
            wp_cache_set($cache_key, $option, self::CACHE_GROUP, self::CACHE_TTL);
            return !empty($option) ? $option : false; 
        }
        public function spbwc_save_option( $id = 0 ) {
            if ( ! current_user_can( 'spbwc_manage_product_builder' ) ) {
                 return array( 'status' => false, 'id' => 0 );
            }
            $modified_date  = new DateTime();
            $title = isset($_POST['title']) ? sanitize_text_field(wp_unslash($_POST['title'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in spbwc_product_builder_options.
            $product_ids = isset($_POST['product_ids']) ? array_map('absint', (array) wp_unslash($_POST['product_ids'])) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in spbwc_product_builder_options.
            $apply_for   = isset($_POST['apply_for']) ? sanitize_text_field(wp_unslash($_POST['apply_for'])) : 'p'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in spbwc_product_builder_options.
            $product_cats = isset($_POST['product_cats']) ? array_map('absint', (array) wp_unslash($_POST['product_cats'])) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in spbwc_product_builder_options.
            $arr            = array(
                'title'        => $title,
                'published'    => 1,
                'product_ids'  => serialize($product_ids),
                'apply_for'    => $apply_for,
                'product_cats' => serialize($product_cats),
                'modified'     => $modified_date->format('Y-m-d H:i:s')
            );
            $post_options_raw = isset( $_POST['options'] ) ? wp_unslash( $_POST['options'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in spbwc_product_builder_options and data sanitized recursively via spbwc_sanitize_recursive.
            $post_options = spbwc_sanitize_recursive( $post_options_raw );
            if (isset($post_options['jsonFields'])) {
                $post_options['fields'] = json_decode(stripslashes($post_options['jsonFields']), true);
                unset($post_options['jsonFields']);
            }

            // Catastrophic-wipe guard. The Visual Builder auto-saves in the
            // background (30s debounce) and both editors serialize via
            // getJsonFields(); either can POST an empty fields[] when the Angular
            // model momentarily has no fields (load race, JS glitch, accidental
            // delete-all). Overwriting an option that currently HAS fields with an
            // empty set wipes every pricing field AND design component (the bug
            // that emptied "BAG"). Refuse to persist an all-empty fields[] over a
            // non-empty option. A deliberate "remove everything" can opt in via the
            // spbwc_allow_empty_fields_save filter, or delete the whole option.
            $spbwc_incoming_fields = ( isset( $post_options['fields'] ) && is_array( $post_options['fields'] ) ) ? $post_options['fields'] : array();
            if ( $id > 0 && 0 === count( $spbwc_incoming_fields ) ) {
                $spbwc_existing      = $this->spbwc_get_option( $id );
                $spbwc_existing_data = ( is_array( $spbwc_existing ) && ! empty( $spbwc_existing['fields'] ) ) ? maybe_unserialize( $spbwc_existing['fields'] ) : array();
                $spbwc_existing_cnt  = ( is_array( $spbwc_existing_data ) && ! empty( $spbwc_existing_data['fields'] ) && is_array( $spbwc_existing_data['fields'] ) ) ? count( $spbwc_existing_data['fields'] ) : 0;
                if ( $spbwc_existing_cnt > 0 && ! apply_filters( 'spbwc_allow_empty_fields_save', false, $id ) ) {
                    return array( 'status' => false, 'id' => $id, 'message' => 'empty_fields_blocked' );
                }
            }

            // Whitelist design_output values. When AngularJS's ngModel value does
            // not match any <option>, the directive injects a hidden
            // <option value="? string:XX ?"> that browsers submit verbatim via
            // FormData(form). Each round-trip nests another marker layer
            // ("? string:? string:? ? ?"), corrupting the saved blob. Force
            // dimension_unit to the known set and dpi to a positive integer.
            if ( ! isset( $post_options['design_output'] ) || ! is_array( $post_options['design_output'] ) ) {
                $post_options['design_output'] = array();
            }
            $allowed_units = array( 'cm', 'in', 'mm', 'px' );
            $unit_raw      = isset( $post_options['design_output']['dimension_unit'] ) ? (string) $post_options['design_output']['dimension_unit'] : '';
            $post_options['design_output']['dimension_unit'] = in_array( $unit_raw, $allowed_units, true ) ? $unit_raw : 'px';
            $dpi_raw = isset( $post_options['design_output']['dpi'] ) ? $post_options['design_output']['dpi'] : 300;
            $dpi_int = (int) $dpi_raw;
            $post_options['design_output']['dpi'] = ( $dpi_int > 0 ) ? $dpi_int : 300;

            $arr['fields'] = serialize($post_options);
            global $wpdb; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Global variable $wpdb.
            $date = new DateTime();
            $previous_product_ids = array();
            if ($id > 0) {
                $previous_option      = $this->spbwc_get_option($id);
                $previous_product_ids = $this->spbwc_extract_product_ids_from_option($previous_option);
            }
            if ($id > 0) {
                $arr['modified']    = $date->format('Y-m-d H:i:s');
                $arr['modified_by'] = wp_get_current_user()->ID;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; caches/transients are flushed below.
                $result             = $wpdb->update("{$wpdb->prefix}storelly_product_builder_options", $arr, array('id' => $id));
            } else {
                $arr['created']     = $date->format('Y-m-d H:i:s');
                $arr['created_by']  = wp_get_current_user()->ID;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; caches/transients are flushed below.
                $result             = $wpdb->insert("{$wpdb->prefix}storelly_product_builder_options", $arr);
                $id                 = $result ?  $wpdb->insert_id : 0;
            }
            if ($result) {
                $affected_products = array_merge($product_ids, $previous_product_ids);
                $this->spbwc_flush_option_caches($id, $affected_products);

                // Sync the per-product authoritative pointer (_spbwc_option_id)
                // so the resolver short-circuits to this option without scanning
                // the table. See docs/SPEC_PRICING_OPTION_ASSIGNMENT.md §3.3.
                $new_set      = ('p' === $apply_for) ? array_map('absint', $product_ids) : array();
                $previous_set = array_map('absint', $previous_product_ids);
                foreach ($new_set as $pid) {
                    if ($pid > 0) {
                        update_post_meta($pid, '_spbwc_option_id', $id);
                    }
                }
                $removed = array_diff($previous_set, $new_set);
                foreach ($removed as $pid) {
                    if ($pid > 0 && (int) get_post_meta($pid, '_spbwc_option_id', true) === (int) $id) {
                        delete_post_meta($pid, '_spbwc_option_id');
                    }
                }
            }
            do_action('storelly_save_print_option', $arr);
            return array(
                'status'    => $result,
                'id'        => $id
            );
        }
        public function spbwc_build_options($options = null) {
            if (is_null($options)) {
                $options = array(
                    'version'                   => SPBWC_PB_NUMBER_VERSION,
                    'fields'                    => array(
                        0   =>  $this->spbwc_clear_transients()
                    ),
                    'design_output'  => array(
                        'dpi'                   => 300,
                        'dimension_unit'        => 'px',
                    )
                );
            }
            // Option-level quantity-break defaults — exposed to AngularJS so
            // the admin UI can bind ng-model without touching the saved blob.
            // Schema mirrors the legacy storage format (val/dis/default).
            if ( ! isset( $options['quantity_enable'] ) )        { $options['quantity_enable']        = 'n'; }
            if ( ! isset( $options['quantity_type'] ) )          { $options['quantity_type']          = 'r'; }
            if ( ! isset( $options['quantity_min'] ) )           { $options['quantity_min']           = 1;   }
            if ( ! isset( $options['quantity_max'] ) )           { $options['quantity_max']           = 100; }
            if ( ! isset( $options['quantity_step'] ) )          { $options['quantity_step']          = 1;   }
            if ( ! isset( $options['quantity_discount_type'] ) ) { $options['quantity_discount_type'] = 'p'; }
            if ( ! isset( $options['quantity_breaks'] ) || ! is_array( $options['quantity_breaks'] ) ) {
                $options['quantity_breaks'] = array();
            }
            // Customer design tools (free-form text/image layers on the canvas).
            // Per-option-set config; resolved with a global fallback at runtime
            // via SPBWC_Storelly_PB_Util::spbwc_get_free_design_tools(). Exposed
            // here so the admin UI can ng-model-bind without a separate fetch.
            if ( ! isset( $options['free_design_tools'] ) || ! is_array( $options['free_design_tools'] ) ) {
                $options['free_design_tools'] = array();
            }
            if ( ! isset( $options['free_design_tools']['text'] ) || ! is_array( $options['free_design_tools']['text'] ) ) {
                $options['free_design_tools']['text'] = array(
                    'enabled'            => 'n',
                    'max_layers'         => 3,
                    'price_per_layer'    => 0,
                    'allow_change_color' => 'y',
                    'default_text'       => '',
                );
            }
            if ( ! isset( $options['free_design_tools']['image'] ) || ! is_array( $options['free_design_tools']['image'] ) ) {
                $options['free_design_tools']['image'] = array(
                    'enabled'         => 'n',
                    'max_layers'      => 2,
                    'price_per_layer' => 0,
                    'allow_type'      => 'png,jpg,jpeg,svg',
                    'min_size'        => 0,
                    'max_size'        => SPBWC_Storelly_PB_Util::spbwc_get_max_upload_default(),
                );
            }
            // Frontend display mode — controls how the option group renders
            // on the product page (Sections list, Matrix grid, or Stepper wizard).
            if ( ! isset( $options['display_mode'] ) || ! in_array( $options['display_mode'], array( 'sections', 'matrix', 'stepper' ), true ) ) {
                $options['display_mode'] = 'sections';
            }
            // Normalize design_output so AngularJS's <select ng-model> finds a
            // matching <option> on load. A stale/corrupted dimension_unit makes
            // ngModelController inject a hidden "? string:XX ?" marker option,
            // which the next save then writes back to DB (see spbwc_save_option).
            if ( ! isset( $options['design_output'] ) || ! is_array( $options['design_output'] ) ) {
                $options['design_output'] = array();
            }
            $allowed_units = array( 'cm', 'in', 'mm', 'px' );
            if ( ! isset( $options['design_output']['dimension_unit'] ) || ! in_array( $options['design_output']['dimension_unit'], $allowed_units, true ) ) {
                $options['design_output']['dimension_unit'] = 'px';
            }
            $dpi_val = isset( $options['design_output']['dpi'] ) ? (int) $options['design_output']['dpi'] : 0;
            if ( $dpi_val <= 0 ) {
                $options['design_output']['dpi'] = 300;
            }
            $options['fields'] = $this->spbwc_recursive_stripslashes($options['fields']);
            foreach ($options['fields'] as $f_key => $field) {
                $field = array_replace_recursive($this->spbwc_clear_transients(), $field);
                foreach ($field as $tab =>  $data) {
                    if ($tab != 'id' && $tab != 'nbpb_type' && $tab != 'nbd_template') {
                        foreach ($data as $key => $f) {
                            $funcname = "build_config_" . $tab . '_' . $key;
                            if (is_callable(array($this, $funcname))) {
                                $options['fields'][$f_key][$tab][$key] = $this->$funcname($f);
                            }
                            if( $key == 'component_icon' ){
                                $options['fields'][$f_key][$tab]['component_icon_url'] =  SPBWC_Storelly_PB_Util::spbwc_get_image_thumbnail( $f );
                            }
                        }
                    }
                    if ($tab == 'nbpb_type') {
                        $options['fields'][$f_key]['nbd_template'] = 'nbd.' . $data;
                    }
                }
            }
            if (isset($options['views'])) {
                foreach ($options['views'] as $vkey => $view) {
                    $view['base'] = isset($view['base']) ? $view['base'] : 0;
                    $options['views'][$vkey]['base'] = $view['base'];
                    $options['views'][$vkey]['base_url'] = SPBWC_Storelly_PB_Util::spbwc_get_image_thumbnail($view['base']);
                }
            }
            return $options;
        }
        public function spbwc_build_config_conditional_depend($value = null) {
            if (is_null($value) || count($value) == 0) $value = array(
                0   =>  array(
                    'id'        => '',
                    'operator'  => 'i',
                    'val'       => ''
                )
            );
            return $value;
        }
        public function spbwc_default_config_field() {
            $field = $this->spbwc_clear_transients();
            foreach ($field as $tab =>  $data) {
                if ($tab != 'id' && $tab != 'nbpb_type' && $tab != 'nbd_template') {
                    foreach ($data as $key => $f) {
                        $funcname = "build_config_" . $tab . '_' . $key;
                        if (is_callable(array($this, $funcname))) {
                            $field[$tab][$key] = $this->$funcname($f);
                        }
                    }
                }
            }
            return $field;
        }
        public function spbwc_recursive_stripslashes($fields) {
            $valid_fields = array();
            foreach ($fields as $key => $field) {
                if (is_array($field)) {
                    $valid_fields[$key] = $this->spbwc_recursive_stripslashes($field);
                } else if (!is_null($field)) {
                    $valid_fields[$key] = stripslashes($field);
                }
            }
            return $valid_fields;
        }
        public function spbwc_clear_transients() {
            return array(
                'id'            => 'f' . round(microtime(true) * 1000),
                'general'       => array(
                    'title'              => null,
                    'description'        => null,
                    'data_type'          => null,
                    'input_type'         => null,
                    'input_option'       => null,
                    'text_option'        => null,
                    'placeholder'        => null,
                    'upload_option'      => null,
                    'enabled'            => null,
                    'required'           => null,
                    'published'          => null,
                    'price_type'         => null,
                    'depend_qty'         => null,
                    'depend_quantity'    => null,
                    'price'              => null,
                    'price_breaks'       => null,
                    'attributes'         => null,
                    'conditional_depend' => null
                ),
                'appearance' => array(
                    'display_type'          => null,
                    'change_image_product'  => null,
                    'show_in_options'       => null,
                    'css_class'             => null
                ),
            );
        }
        /**
         * Normalize a legacy build_config_* input.
         *
         * Older saved option blobs stored entire config arrays under the
         * `general.{key}` slot (e.g. `general.title = array(title,value,type)`).
         * Current code expects a scalar value here. This helper unwraps the
         * nested `value` so re-builders receive the right shape regardless
         * of which serialization the row was created with.
         *
         * @param mixed  $value   The value to normalize.
         * @param string $default Fallback when value is missing.
         * @return string|int|float|bool
         */
        private function spbwc_legacy_scalar( $value, $default = '' ) {
            if ( is_array( $value ) && array_key_exists( 'value', $value ) ) {
                $value = $value['value'];
            }
            if ( is_null( $value ) ) {
                return $default;
            }
            if ( is_scalar( $value ) ) {
                return $value;
            }
            return $default;
        }

        public function build_config_general_title($value = null) {
            $value = $this->spbwc_legacy_scalar($value, __('Option name', 'storelly-product-builder-for-woocommerce'));
            if ($value === '') $value = __('Option name', 'storelly-product-builder-for-woocommerce');
            return array(
                'title'         => __('Option name', 'storelly-product-builder-for-woocommerce'),
                'description'   =>  '',
                'value'         => $value,
                'type'          => 'text'
            );
        }
        public function build_config_general_description($value = null) {
            $value = $this->spbwc_legacy_scalar($value, __('Option description', 'storelly-product-builder-for-woocommerce'));
            return array(
                'title'         => __('Description', 'storelly-product-builder-for-woocommerce'),
                'description'   => '',
                'value'         => $value,
                'type'          => 'textarea'
            );
        }
        public function build_config_general_data_type($value = null) {
            $value = $this->spbwc_legacy_scalar($value, 'm');
            if ($value === '') $value = 'm';
            return array(
                'title'         => esc_html__('Data type', 'storelly-product-builder-for-woocommerce'),
                'description'   => '',
                'value'         => $value,
                'type'          => 'dropdown',
                'options'       => array(
                    array(
                        'key'       => 'i',
                        'text'      => esc_html__('Custom input', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'm',
                        'text'      => esc_html__('Multiple options', 'storelly-product-builder-for-woocommerce')
                    )
                )
            );
        }
        public function build_config_general_input_type($value = null) {
            $value = $this->spbwc_legacy_scalar($value, 't');
            if ($value === '') $value = 't';
            return array(
                'title'         => esc_html__('Input type', 'storelly-product-builder-for-woocommerce'),
                'description'   =>  '',
                'value'         => $value,
                'type'          => 'dropdown',
                'depend'        => array(
                    array(
                        'field'     =>  'data_type',
                        'operator'  =>  '=',
                        'value'     =>  'i'
                    )
                ),
                'options'       => array(
                    array(
                        'key'       => 't',
                        'text'      => esc_html__('Text', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'n',
                        'text'      => esc_html__('Number', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'r',
                        'text'      => esc_html__('Number range', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'u',
                        'text'      => esc_html__('Upload', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'a',
                        'text'      => esc_html__('Textarea', 'storelly-product-builder-for-woocommerce')
                    )
                )
            );
        }
        public function build_config_general_input_option($value = null) {
            if (is_null($value)) {
                $value = array(
                    'min'       => 1,
                    'max'       => 100,
                    'step'      => 1,
                    'default'   => 1
                );
            }
            if (!isset($value['default'])) $value['default'] = $value['min'];
            return array(
                'title'         => esc_html__('Input option', 'storelly-product-builder-for-woocommerce'),
                'description'   => '',
                'value'         => $value,
                'type'          => 'table',
                'depend'        => array(
                    array(
                        'field'     => 'data_type',
                        'operator'  => '=',
                        'value'     => 'i'
                    ),
                    array(
                        'field'     => 'input_type',
                        'operator'  => '#',
                        'value'     => 't'
                    ),
                    array(
                        'field'     => 'input_type',
                        'operator'  => '#',
                        'value'     => 'u'
                    ),
                    array(
                        'field'     => 'input_type',
                        'operator'  => '#',
                        'value'     => 'a'
                    )
                )
            );
        }
        public function build_config_general_text_option($value = null) {
            if (is_null($value)) {
                $value = array(
                    'min'   =>  0,
                    'max'   =>  999
                );
            }
            return array(
                'title'         => esc_html__('Text input option', 'storelly-product-builder-for-woocommerce'),
                'description'   =>  '',
                'value'         => $value,
                'type'          => 'table',
                'depend'        =>  array(
                    array(
                        'field'     =>  'data_type',
                        'operator'  =>  '=',
                        'value'     =>  'i'
                    ),
                    array(
                        'field'     =>  'input_type',
                        'operator'  =>  '=',
                        'value'     =>  't,a'
                    )
                )
            );
        }
        public function build_config_general_enabled($value = null) {
            $value = $this->spbwc_legacy_scalar($value, 'y');
            if ($value === '') $value = 'y';
            return array(
                'title'         => __('Enabled', 'storelly-product-builder-for-woocommerce'),
                'description'   => __('Choose whether the option is enabled or not.', 'storelly-product-builder-for-woocommerce'),
                'value'         => $value,
                'type'          => 'dropdown',
                'options'       => array(
                    array(
                        'key'       => 'y',
                        'text'      => __('Yes', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'n',
                        'text'      => __('No', 'storelly-product-builder-for-woocommerce')
                    )
                )
            );
        }
        public function build_config_general_published($value = null) {
            $value = $this->spbwc_legacy_scalar($value, 'y');
            if ($value === '') $value = 'y';
            return array(
                'title'         => __('Published', 'storelly-product-builder-for-woocommerce'),
                'description'   => __('Show in summary options or not.', 'storelly-product-builder-for-woocommerce'),
                'value'         => $value,
                'type'          => 'dropdown',
                'options' =>    array(
                    array(
                        'key'       => 'y',
                        'text'      => __('Yes', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'n',
                        'text'      => __('No', 'storelly-product-builder-for-woocommerce')
                    )
                )
            );
        }
        public function build_config_general_required($value = null) {
            $value = $this->spbwc_legacy_scalar($value, 'n');
            if ($value === '') $value = 'n';
            return array(
                'title'         => __('Required', 'storelly-product-builder-for-woocommerce'),
                'description'   => __('Choose whether the option is required or not.', 'storelly-product-builder-for-woocommerce'),
                'value'         => $value,
                'type'          => 'dropdown',
                'options'       => array(
                    array(
                        'key'       => 'y',
                        'text'      => __('Yes', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'n',
                        'text'      => __('No', 'storelly-product-builder-for-woocommerce')
                    )
                ),
                'depend'        => array(
                    array(
                        'field'     => 'published',
                        'operator'  => '#',
                        'value'     => 'n'
                    )
                )
            );
        }
        public function build_config_general_upload_option($value = null) {
            if (is_null($value)) {
                $value = array(
                    'min_size'      =>  0,
                    'max_size'      =>  SPBWC_Storelly_PB_Util::spbwc_get_max_upload_default(),
                    'allow_type'    =>  'pdf,ai,eps,psd,png,jpg,jpeg,gif,svg,tiff,webp,bmp'
                );
            }
            return array(
                'title'         => esc_html__('Upload file option', 'storelly-product-builder-for-woocommerce'),
                'description'   =>  '',
                'value'         => $value,
                'type'          => 'table',
                'depend'        =>  array(
                    array(
                        'field'     =>  'data_type',
                        'operator'  =>  '=',
                        'value'     =>  'i'
                    ),
                    array(
                        'field'     =>  'input_type',
                        'operator'  =>  '=',
                        'value'     =>  'u'
                    )
                )
            );
        }
        public function build_config_general_price_type($value = null) {
            $value = $this->spbwc_legacy_scalar($value, 'f');
            if ($value === '') $value = 'f';
            return array(
                'title'         => esc_html__('Price type', 'storelly-product-builder-for-woocommerce'),
                'description'   => esc_html__('Here you can choose how the price is calculated. Depending on the field there various types you can choose.', 'storelly-product-builder-for-woocommerce'),
                'value'         => $value,
                'type'          => 'dropdown',
                'options'       => array(
                    array(
                        'key'       => 'f',
                        'text'      => esc_html__('Fixed amount', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'p',
                        'text'      => esc_html__('Percent of the original price', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'p+',
                        'text'      => esc_html__('Percent of the original price + options', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'c',
                        'text'      => esc_html__('Current value * price', 'storelly-product-builder-for-woocommerce'),
                        'depend'    => array(
                            array(
                                'field'     => 'data_type',
                                'operator'  => '=',
                                'value'     => 'i'
                            ),
                            array(
                                'field'     => 'input_type',
                                'operator'  => '#',
                                'value'     => 'u'
                            ),
                            array(
                                'field'     => 'input_type',
                                'operator'  => '#',
                                'value'     => 't'
                            ),
                            array(
                                'field'     => 'input_type',
                                'operator'  => '#',
                                'value'     => 'a'
                            )
                        )
                    ),
                    array(
                        'key'       => 'cp',
                        'text'      => esc_html__('Price per char', 'storelly-product-builder-for-woocommerce'),
                        'depend'    => array(
                            array(
                                'field'     => 'data_type',
                                'operator'  => '=',
                                'value'     => 'i'
                            ),
                            array(
                                'field'     => 'input_type',
                                'operator'  => '=',
                                'value'     => 't'
                            )
                        )
                    ),
                )
            );
        }
        public function build_config_general_price($value = null) {
            $value = $this->spbwc_legacy_scalar($value, '');
            return array(
                'title'         => esc_html__('Additional Price', 'storelly-product-builder-for-woocommerce'),
                'description'   => esc_html__('Enter the price for this field or leave it blank for no price.', 'storelly-product-builder-for-woocommerce'),
                'value'         => $value,
                'depend'        => array(
                    array(
                        'field'     => 'depend_quantity',
                        'operator'  => '#',
                        'value'     => 'y'
                    ),
                    array(
                        'field'     => 'data_type',
                        'operator'  => '=',
                        'value'     => 'i'
                    )
                ),
                'type'          => 'number'
            );
        }
        public function build_config_general_placeholder($value = null) {
            $value = $this->spbwc_legacy_scalar($value, '');
            return array(
                'title'         => esc_html__('Placeholder', 'storelly-product-builder-for-woocommerce'),
                'description'   => '',
                'value'         => $value,
                'type'          => 'text',
                'depend'        => array(
                    array(
                        'field'     => 'data_type',
                        'operator'  => '=',
                        'value'     => 'i'
                    ),
                    array(
                        'field'     => 'input_type',
                        'operator'  => '=',
                        'value'     => 't,a'
                    )
                )
            );
        }
        public function build_config_general_depend_qty($value = null) {
            $value = $this->spbwc_legacy_scalar($value, 'y');
            if ($value === '') $value = 'y';
            return array(
                'title'         => esc_html__('Depend quantity', 'storelly-product-builder-for-woocommerce'),
                'description'   => esc_html__('If choose No, the additional price will be apply for cart item independently with the quantity.', 'storelly-product-builder-for-woocommerce'),
                'value'         => $value,
                'type'          => 'dropdown',
                'options'       => array(
                    array(
                        'key'       => 'y',
                        'text'      => esc_html__('Yes', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'n',
                        'text'      => esc_html__('No, the additional price is cart item fee', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'n2',
                        'text'      => esc_html__('No, the additional price is fixed amount for all items', 'storelly-product-builder-for-woocommerce')
                    )
                )
            );
        }
        public function build_config_general_depend_quantity($value = null) {
            $value = $this->spbwc_legacy_scalar($value, 'n');
            if ($value === '') $value = 'n';
            return array(
                'title'         => esc_html__('Depend quantity breaks', 'storelly-product-builder-for-woocommerce'),
                'description'   => '',
                'value'         => $value,
                'type'          => 'dropdown',
                'options'       => array(
                    array(
                        'key'       => 'y',
                        'text'      => esc_html__('Yes', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'       => 'n',
                        'text'      => esc_html__('No', 'storelly-product-builder-for-woocommerce')
                    )
                )
            );
        }
        public function build_config_general_price_breaks($value = null) {
            if ( is_array( $value ) && array_key_exists( 'value', $value ) ) {
                $value = $value['value'];
            }
            if ( ! is_array( $value ) ) {
                $value = array( '' );
            }
            return array(
                'title'         => esc_html__('Price depend quantity breaks', 'storelly-product-builder-for-woocommerce'),
                'description'   => '',
                'value'         => $value,
                'type'          => 'single_quantity_depend',
                'depend'        => array(
                    array(
                        'field'     => 'depend_quantity',
                        'operator'  => '=',
                        'value'     => 'y'
                    ),
                    array(
                        'field'     => 'data_type',
                        'operator'  => '=',
                        'value'     => 'i'
                    )
                )
            );
        }
        private function spbwc_normalize_attr_price( $price ) {
            if ( is_array( $price ) ) {
                return $price;
            }
            if ( $price === '' || $price === null ) {
                return array();
            }
            return array( $price );
        }
        public function build_config_general_attributes($attributes = null) {
            if (is_null($attributes)) {
                $options = array(
                    0 => array(
                        'name'                  => __('Attribute name', 'storelly-product-builder-for-woocommerce'),
                        'des'                   => '',
                        'price'                 => array(),
                        'selected'              => 0,
                        'preview_type'          => 'i',
                        'image'                 => 0,
                        'image_url'             => '',
                        'product_image'         => 0,
                        'product_image_url'     => '',
                        'color'                 => '#ffffff',
                        'enable_con'            => 0,
                        'enable_subattr'        => 0,
                        'sub_attributes'        => array(),
                        'sattr_display_type'    => 's',
                    )
                );
            } else {
                $options = $attributes['options'];
            };
            foreach ($options as $key => $option) {
                // Normalize to 'on'/'off' so the editor checkbox (ng-model) binds
                // reliably and the buyer side (== 'on') stays consistent for
                // legacy/imported values like 1/true/'1'.
                $raw_enable_subattr                  = isset( $options[$key]['enable_subattr'] ) ? $options[$key]['enable_subattr'] : 'off';
                $options[$key]['enable_subattr']     = ( $raw_enable_subattr === 'on' || $raw_enable_subattr === true || $raw_enable_subattr === 1 || $raw_enable_subattr === '1' ) ? 'on' : 'off';
                $options[$key]['sub_attributes']     = isset( $options[$key]['sub_attributes'] ) ? $options[$key]['sub_attributes'] : array();
                $options[$key]['sattr_display_type'] = isset( $options[$key]['sattr_display_type'] ) ? $options[$key]['sattr_display_type'] : 's';
                // Normalize price to array form [value] so the editor's
                // ng-model="op.price[0]" binds. Legacy/imported attributes may
                // store price as a scalar, which otherwise shows 0 when expanded.
                $options[$key]['price'] = $this->spbwc_normalize_attr_price( isset( $options[$key]['price'] ) ? $options[$key]['price'] : array() );
                foreach ( $options[$key]['sub_attributes'] as $sak => $sa ) {
                    $options[$key]['sub_attributes'][$sak]['price'] = $this->spbwc_normalize_attr_price( isset( $sa['price'] ) ? $sa['price'] : array() );
                }
                $options[$key]['image_url']          = SPBWC_Storelly_PB_Util::spbwc_get_image_thumbnail($option['image']);
                if (isset($options[$key]['product_image'])) {
                    $options[$key]['product_image_url'] = SPBWC_Storelly_PB_Util::spbwc_get_image_thumbnail($option['product_image']);
                }
                if( isset( $option['enable_subattr'] ) ){
                    foreach( $options[$key]['sub_attributes'] as $sak => $sa ){
                        $options[$key]['sub_attributes'][$sak]['image_url'] = SPBWC_Storelly_PB_Util::spbwc_get_image_thumbnail( $sa['image'] );
                    }
                }
            }
            $same_size          = isset($attributes['same_size']) ? $attributes['same_size'] : 'y';
            $bg_type            = isset($attributes['bg_type']) ? $attributes['bg_type'] : 'i';
            $show_as_pt         = isset($attributes['show_as_pt']) ? $attributes['show_as_pt'] : 'n';
            $number_of_sides    = isset($attributes['number_of_sides']) ? $attributes['number_of_sides'] : 2;
            return array(
                'title'           => __('Attributes', 'storelly-product-builder-for-woocommerce'),
                'description'     => __('Attributes let you define extra product data, such as size or color.','storelly-product-builder-for-woocommerce'),
                'type'            => 'attributes',
                'same_size'       => $same_size,
                'bg_type'         => $bg_type,
                'show_as_pt'      => $show_as_pt,
                'number_of_sides' => $number_of_sides,
                'options'         => $options
            );
        }
        public function build_config_general_pb_config($configs) {
            foreach ($configs as $key => $o_config) {
                foreach ($o_config as $skey => $so_config) {
                    foreach ($so_config['views'] as $vkey => $view) {
                        $configs[$key][$skey]['views'][$vkey]['display']    = (isset($view['display']) && $view['display'] == 'on') ? true : false;
                        $configs[$key][$skey]['views'][$vkey]['image_url']  = SPBWC_Storelly_PB_Util::spbwc_get_image_thumbnail($view['image']);
                    }
                }
            }
            return $configs;
        }
        public function build_config_general_nbpb_text_configs($configs) {
            if (!isset($configs['views'])) $configs['views'] = array();
            foreach ($configs['views'] as $key => $view) {
                $configs['views'][$key]['display'] = (isset($view['display']) && $view['display'] == 'on') ? true : false;
            }
            return $configs;
        }
        public function build_config_general_nbpb_image_configs($configs) {
            if (!isset($configs['views'])) $configs['views'] = array();
            foreach ($configs['views'] as $key => $view) {
                $configs['views'][$key]['display'] = (isset($view['display']) && $view['display'] == 'on') ? true : false;
            }
            return $configs;
        }
        public function build_config_appearance_display_type($value = null) {
            // Default new fields to Swatch (visual tiles) rather than a plain list.
            // swatch.php renders a tasteful gradient/colour tile even for text-only
            // attributes (no image required), so it reads well for any option set.
            // Existing fields keep whatever type they were saved with.
            if (is_null($value)) $value = 's';
            return array(
                'title'         => __('Display type', 'storelly-product-builder-for-woocommerce'),
                'description'   => '',
                'value'         => $value,
                'type'          => 'dropdown',
                'options'       => array(
                    array(
                        'key'   => 'd',
                        'text'  => __('Dropdown', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'   => 'r',
                        'text'  => __('Radio button', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'   => 's',
                        'text'  => __('Swatch', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'   => 'l',
                        'text'  => __('Label', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'   => 'ad',
                        'text'  => __('Advanced Dropdown', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'   => 'xl',
                        'text'  => __('Large label', 'storelly-product-builder-for-woocommerce')
                    )
                )
            );
        }
        public function build_config_appearance_change_image_product($value = null) {
            if (is_null($value)) $value = 'n';
            return array(
                'title'         => __('Changes product image', 'storelly-product-builder-for-woocommerce'),
                'description'   => __('Choose whether to change the product image.', 'storelly-product-builder-for-woocommerce'),
                'type'          => 'dropdown',
                'value'         => $value,
                'options'       => array(
                    array(
                        'key'   => 'y',
                        'text'  => __('Yes', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'   => 'n',
                        'text'  => __('No', 'storelly-product-builder-for-woocommerce')
                    )
                )
            );
        }
        public function build_config_appearance_show_in_options($value = null) {
            // Design components (nbpb_type = nbpb_com) carry their own price/swatches, so by
            // default they ALSO appear in the storefront product-options list — buyers can pick
            // them (and see the price) without opening the design editor. Selection stays in
            // sync with the editor via the update_nbo_options bridge. Set to 'n' per component
            // to keep it editor-only.
            if (is_null($value)) $value = 'y';
            return array(
                'title'         => __('Show in product options list', 'storelly-product-builder-for-woocommerce'),
                'description'   => __('Also let buyers choose this design component (and see its price) in the product options, not only inside the design editor.', 'storelly-product-builder-for-woocommerce'),
                'type'          => 'dropdown',
                'value'         => $value,
                'options'       => array(
                    array(
                        'key'   => 'y',
                        'text'  => __('Yes', 'storelly-product-builder-for-woocommerce')
                    ),
                    array(
                        'key'   => 'n',
                        'text'  => __('No', 'storelly-product-builder-for-woocommerce')
                    )
                )
            );
        }
        public function build_config_appearance_css_class($value = null) {
            if (is_null($value)) $value = '';
            return array(
                'title'         => __('CSS Class', 'storelly-product-builder-for-woocommerce'),
                'description'   => '',
                'type'          => 'text',
                'value'         => $value
            );
        }
        function spbwc_storelly_option_i18n() {
            return array(
                'nbpb_com'              => esc_html__('Component', 'storelly-product-builder-for-woocommerce'),
                'nbpb_text'             => esc_html__('Text', 'storelly-product-builder-for-woocommerce'),
                'nbpb_image'            => esc_html__('Image', 'storelly-product-builder-for-woocommerce'),
                'attribute_name'        => esc_html__('Attribute name', 'storelly-product-builder-for-woocommerce'),
                'sub_attribute_name'    => esc_html__('Sub attribute name', 'storelly-product-builder-for-woocommerce'),
                'view_name'             => esc_html__('Front', 'storelly-product-builder-for-woocommerce'),
                'choose_image'          => esc_html__('Choose image', 'storelly-product-builder-for-woocommerce'),
                /* translators: %s = product name. Shown as the media picker title so the merchant knows the picker is showing that one product's images. */
                'media_scope_title'     => esc_html__('Images for: %s', 'storelly-product-builder-for-woocommerce'),
                'error_try_again'       => esc_html__('Error. Please try again later.', 'storelly-product-builder-for-woocommerce'),
            );
        }
        public function spbwc_add_meta_boxes() {
            add_meta_box('storelly_product_builder', __('Storelly product builder', 'storelly-product-builder-for-woocommerce'), array($this, 'spbwc_meta_box'), 'product', 'normal', 'high');
        }
        public function spbwc_meta_box() {
            $post_id            = get_the_ID();
            $nbdpb_enable       = get_post_meta($post_id, '_storelly_pb_enable', true);
            $spbwc_enable_quote = get_post_meta($post_id, '_spbwc_enable_quote', true);
            $spbwc_quote_display_mode = get_post_meta($post_id, '_spbwc_quote_display_mode', true);
            $option_id          = $this->spbwc_get_product_option($post_id);
            $option_id          = $option_id ? $option_id : 0;
            $option_title       = '';
            $option_row         = array();
            if ($option_id > 0) {
                $option_row = $this->spbwc_get_option($option_id);
                $option_title = is_array($option_row) && !empty($option_row['title']) ? $option_row['title'] : '';
            }

            // Option summary for the control-panel card (field count, designer
            // presence, a few field titles for chips). See
            // docs/SPEC_LINKED_PRODUCT_UX.md §3.2.
            $summary       = $this->spbwc_summarize_option($option_id);
            $field_count   = (int) $summary['field_count'];
            $has_designer  = (bool) $summary['has_designer'];
            $field_titles  = $summary['field_titles'];
            $field_chips   = array_slice($field_titles, 0, 3);
            $field_overflow = max(0, count($field_titles) - count($field_chips));

            // Human label combining cart vs. quote intent.
            $display_label = $this->spbwc_quote_display_label($spbwc_enable_quote, $spbwc_quote_display_mode);

            // Products other than this one that the mapped option also targets —
            // drives the "Shared by N products" badge + disclosure list (§2.4).
            $shared_products = array();
            if ($option_id > 0) {
                $option_pids = $this->spbwc_extract_product_ids_from_option($option_row);
                foreach ($option_pids as $shared_pid) {
                    if ((int) $shared_pid === (int) $post_id) {
                        continue;
                    }
                    if (count($shared_products) >= 20) {
                        break;
                    }
                    $shared_products[] = array(
                        'id'    => (int) $shared_pid,
                        'title' => get_the_title($shared_pid),
                        'link'  => (string) get_edit_post_link($shared_pid),
                    );
                }
            }
            $shared_count = count($shared_products);

            // Published options for the Swap dropdown (id + title, excluding the
            // one currently mapped).
            $swap_options = array();
            foreach ((array) $this->spbwc_get_cached_published_options() as $swap_row) {
                $swap_id = isset($swap_row['id']) ? absint($swap_row['id']) : 0;
                if ($swap_id <= 0 || $swap_id === (int) $option_id) {
                    continue;
                }
                $swap_full = $this->spbwc_get_option($swap_id);
                $swap_title = is_array($swap_full) && !empty($swap_full['title'])
                    ? (string) $swap_full['title']
                    : sprintf(
                        /* translators: %d is the numeric option id used when an option row has no title. */
                        esc_html__('Option #%d', 'storelly-product-builder-for-woocommerce'),
                        $swap_id
                    );
                $swap_options[] = array('id' => $swap_id, 'title' => $swap_title);
            }

            // Nonce shared by the Swap + Unlink AJAX actions.
            $spbwc_link_nonce = wp_create_nonce('spbwc_link_product_option');

            // Storefront URL for the "Preview on store" quick link + the global
            // Quote Settings page for the quote-default hint.
            $spbwc_front_url          = get_permalink($post_id);
            $spbwc_quote_settings_url = defined('SPBWC_PB_QUOTES_SLUG') ? admin_url('admin.php?page=' . SPBWC_PB_QUOTES_SLUG) : '';

            // Defensive: surface legacy data where more than one product-level
            // option still claims this product. The new apply/save paths prevent
            // this; the warning helps merchants clean up older duplicates.
            $extra_options = $this->spbwc_find_extra_product_level_options($post_id, $option_id);
            // Same-tab navigation into the builder, carrying product_id so the
            // editor renders the breadcrumb + "Save & back to product" return.
            $link_edit_option   = add_query_arg(
                array(
                    'product_id'    => $post_id,
                    'action'        => $option_id > 0 ? 'edit' : 'create',
                    'paged'         => 1,
                    'id'            => $option_id,
                    'spbwc_return'  => 1,
                ),
                admin_url('admin.php?page=' . SPBWC_PB_BUILDER_SLUG)
            );
            include_once(SPBWC_PB_PLUGIN_DIR . 'views/options/meta-box.php');
        }

        /**
         * Summarize a pricing option for the product metabox control panel:
         * field count, whether it contains a designer component, and the field
         * titles (for the chip row). Best-effort and read-only.
         *
         * @param int $option_id Option row id (0 → empty summary).
         * @return array{field_count:int, has_designer:bool, field_titles:array<int,string>}
         */
        public function spbwc_summarize_option($option_id) {
            $summary = array(
                'field_count'  => 0,
                'has_designer' => false,
                'field_titles' => array(),
            );
            $option_id = absint($option_id);
            if ($option_id <= 0) {
                return $summary;
            }
            $row = $this->spbwc_get_option($option_id);
            if (empty($row) || empty($row['fields'])) {
                return $summary;
            }
            $raw = maybe_unserialize($row['fields']);
            if (!is_array($raw) || empty($raw['fields']) || !is_array($raw['fields'])) {
                return $summary;
            }
            $summary['field_count'] = count($raw['fields']);
            foreach ($raw['fields'] as $field) {
                if (!is_array($field)) {
                    continue;
                }
                if (!empty($field['nbpb_type']) && 'nbpb_com' === $field['nbpb_type']) {
                    $summary['has_designer'] = true;
                }
                $general = isset($field['general']) && is_array($field['general']) ? $field['general'] : array();
                $title   = '';
                if (isset($general['title']['value'])) {
                    $title = (string) $general['title']['value'];
                } elseif (isset($general['title']) && is_string($general['title'])) {
                    $title = (string) $general['title'];
                }
                $title = trim(wp_strip_all_tags($title));
                if ('' !== $title) {
                    $summary['field_titles'][] = $title;
                }
            }
            return $summary;
        }

        /**
         * Human label for the product's cart-vs-quote intent, shown in the
         * metabox option summary.
         *
         * @param mixed  $enable_quote Truthy when "Enable request quote" is on.
         * @param string $display_mode One of '' | both | replace | quote_only.
         * @return string
         */
        public function spbwc_quote_display_label($enable_quote, $display_mode) {
            if (empty($enable_quote)) {
                return esc_html__('Add to cart', 'storelly-product-builder-for-woocommerce');
            }
            switch ((string) $display_mode) {
                case 'replace':
                    return esc_html__('Get Quote (keeps price)', 'storelly-product-builder-for-woocommerce');
                case 'quote_only':
                    return esc_html__('Quote only', 'storelly-product-builder-for-woocommerce');
                case 'both':
                    return esc_html__('Add to cart + Quote', 'storelly-product-builder-for-woocommerce');
                default:
                    return esc_html__('Add to cart + Quote (default)', 'storelly-product-builder-for-woocommerce');
            }
        }
        public function spbwc_get_product_option($product_id) {
            $product_id = absint($product_id);
            if ($product_id <= 0) {
                return '';
            }
            $cache_key = 'spbwc_product_builder_' . $product_id;
            $cached    = get_transient($cache_key);
            if (false !== $cached) {
                return $cached;
            }

            // Step 1 — authoritative per-product pointer. Written whenever a
            // product is explicitly added to a product-level option (via the
            // builder save handler or the template applier). Validated against
            // the option still existing and still being published.
            // See docs/SPEC_PRICING_OPTION_ASSIGNMENT.md §3.2.
            $pointer = (int) get_post_meta($product_id, '_spbwc_option_id', true);
            if ($pointer > 0) {
                $pointed = $this->spbwc_get_option($pointer);
                if (is_array($pointed) && isset($pointed['published']) && 1 === (int) $pointed['published']) {
                    set_transient($cache_key, $pointer);
                    return $pointer;
                }
            }

            // Step 2 — fallback scan for legacy data with no pointer. Product-
            // level ('p') matches always beat category-level ('c') matches
            // (Rule 3); newest id wins inside the chosen tier as the
            // deterministic tiebreaker.
            $options   = $this->spbwc_get_cached_published_options();
            $option_id = '';
            if (!empty($options)) {
                $p_bucket        = array();
                $c_bucket        = array();
                $product_cat_ids = null;

                foreach ($options as $option) {
                    $apply_for = isset($option['apply_for']) ? $option['apply_for'] : 'p';
                    if ('p' === $apply_for) {
                        $products = $this->spbwc_extract_product_ids_from_option($option);
                        if (in_array($product_id, $products, true)) {
                            $p_bucket[] = $option;
                        }
                    } elseif ('c' === $apply_for) {
                        if (null === $product_cat_ids) {
                            $product_cat_ids = array();
                            $terms = get_the_terms($product_id, 'product_cat');
                            if (!is_wp_error($terms) && !empty($terms)) {
                                foreach ($terms as $term) {
                                    $product_cat_ids[] = (int) $term->term_id;
                                }
                            }
                        }
                        if (!empty($product_cat_ids)) {
                            $option_cats = $this->spbwc_extract_product_cats_from_option($option);
                            $intersect   = array_intersect($product_cat_ids, $option_cats);
                            if (!empty($intersect)) {
                                $c_bucket[] = $option;
                            }
                        }
                    }
                }

                $bucket = !empty($p_bucket) ? $p_bucket : $c_bucket;
                if (!empty($bucket)) {
                    $picked = $bucket[0];
                    foreach ($bucket as $row) {
                        if (isset($row['id'], $picked['id']) && (int) $row['id'] > (int) $picked['id']) {
                            $picked = $row;
                        }
                    }
                    $option_id = isset($picked['id']) ? absint($picked['id']) : '';
                }
                if ($option_id) {
                    set_transient($cache_key, $option_id);
                }
            }
            return $option_id;
        }

        /**
         * Find published product-level ('p') options that still list this product
         * besides the currently-rendered one. Used by the product edit metabox to
         * surface legacy duplicates so the merchant can clean them up.
         *
         * @param int $product_id        Product post ID.
         * @param int $exclude_option_id Option ID to omit from results (usually the
         *                               currently rendered one).
         * @return array<int, array{id:int, title:string}>
         */
        public function spbwc_find_extra_product_level_options($product_id, $exclude_option_id = 0) {
            $product_id        = absint($product_id);
            $exclude_option_id = absint($exclude_option_id);
            if ($product_id <= 0) {
                return array();
            }
            $extras  = array();
            $options = $this->spbwc_get_cached_published_options();
            foreach ((array) $options as $option) {
                $apply_for = isset($option['apply_for']) ? $option['apply_for'] : 'p';
                if ('p' !== $apply_for) {
                    continue;
                }
                $oid = isset($option['id']) ? absint($option['id']) : 0;
                if ($oid <= 0 || $oid === $exclude_option_id) {
                    continue;
                }
                $pids = $this->spbwc_extract_product_ids_from_option($option);
                if (!in_array($product_id, $pids, true)) {
                    continue;
                }
                $full     = $this->spbwc_get_option($oid);
                $fallback = sprintf(
                    /* translators: %d is the numeric option id used as a fallback when an option row has no title. */
                    esc_html__('Option #%d', 'storelly-product-builder-for-woocommerce'),
                    $oid
                );
                $extras[] = array(
                    'id'    => $oid,
                    'title' => is_array($full) && !empty($full['title']) ? (string) $full['title'] : $fallback,
                );
            }
            return $extras;
        }
        /**
         * Add or remove a product id from an option row's serialized
         * product_ids list, then flush the option caches. Keeps the fallback
         * resolver + list table consistent when the pointer is repointed.
         *
         * @param int  $option_id  Option row id.
         * @param int  $product_id Product post id.
         * @param bool $present    True → ensure membership; false → remove.
         * @return void
         */
        protected function spbwc_set_option_product_membership($option_id, $product_id, $present) {
            $option_id  = absint($option_id);
            $product_id = absint($product_id);
            if ($option_id <= 0 || $product_id <= 0) {
                return;
            }
            $row = $this->spbwc_get_option($option_id);
            if (empty($row)) {
                return;
            }
            $pids    = $this->spbwc_extract_product_ids_from_option($row);
            $changed = false;
            if ($present && !in_array($product_id, $pids, true)) {
                $pids[]  = $product_id;
                $changed = true;
            } elseif (!$present && in_array($product_id, $pids, true)) {
                $pids    = array_values(array_diff($pids, array($product_id)));
                $changed = true;
            }
            if (!$changed) {
                return;
            }
            global $wpdb; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Global variable $wpdb.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin pointer maintenance; caches flushed below.
            $wpdb->update(
                $wpdb->prefix . 'storelly_product_builder_options',
                array('product_ids' => serialize(array_map('absint', $pids))), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Mirrors spbwc_save_option storage format.
                array('id' => $option_id),
                array('%s'),
                array('%d')
            );
            $this->spbwc_flush_option_caches($option_id);
        }

        /**
         * Dismissible success notice on the product edit screen after the
         * Save&back / Swap / Unlink linked-product actions. Reads ?spbwc_notice.
         * See docs/SPEC_LINKED_PRODUCT_UX.md §3.3.
         */
        public function spbwc_product_admin_notices() {
            $screen = function_exists('get_current_screen') ? get_current_screen() : null;
            if (!$screen || !isset($screen->post_type) || 'product' !== $screen->post_type) {
                return;
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only UI hint flag set by our own redirect; no state change.
            $notice = isset($_GET['spbwc_notice']) ? sanitize_key(wp_unslash($_GET['spbwc_notice'])) : '';
            if ('' === $notice) {
                return;
            }
            $messages = array(
                'saved'    => __('Pricing option saved.', 'storelly-product-builder-for-woocommerce'),
                'swapped'  => __('Linked pricing option changed.', 'storelly-product-builder-for-woocommerce'),
                'unlinked' => __('Pricing option unlinked from this product.', 'storelly-product-builder-for-woocommerce'),
            );
            if (!isset($messages[$notice])) {
                return;
            }
            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html($messages[$notice])
            );
        }

        /**
         * AJAX — repoint a product to a different published pricing option from
         * the product edit metabox. Move semantics: the product leaves its old
         * option's list and joins the new one. See
         * docs/SPEC_LINKED_PRODUCT_UX.md §3.3.
         */
        public function spbwc_swap_product_option() {
            check_ajax_referer('spbwc_link_product_option', 'nonce');
            $product_id = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
            $option_id  = isset($_POST['option_id']) ? absint($_POST['option_id']) : 0;
            if (!$product_id || !current_user_can('edit_post', $product_id)) {
                wp_send_json_error(array('msg' => esc_html__('You do not have permission to edit this product.', 'storelly-product-builder-for-woocommerce')), 403);
            }
            if (!$option_id) {
                wp_send_json_error(array('msg' => esc_html__('Missing option.', 'storelly-product-builder-for-woocommerce')));
            }
            $target = $this->spbwc_get_option($option_id);
            if (empty($target) || empty($target['published'])) {
                wp_send_json_error(array('msg' => esc_html__('That option is not available.', 'storelly-product-builder-for-woocommerce')));
            }

            $previous = (int) get_post_meta($product_id, '_spbwc_option_id', true);
            if ($previous && $previous !== $option_id) {
                $this->spbwc_set_option_product_membership($previous, $product_id, false);
            }
            update_post_meta($product_id, '_spbwc_option_id', $option_id);
            $this->spbwc_set_option_product_membership($option_id, $product_id, true);
            $this->spbwc_flush_option_caches($option_id);

            wp_send_json_success(array('option_id' => $option_id));
        }

        /**
         * AJAX — clear the product→option pointer (unlink) from the metabox. The
         * option row itself is preserved; only this product is detached.
         */
        public function spbwc_unlink_product_option() {
            check_ajax_referer('spbwc_link_product_option', 'nonce');
            $product_id = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
            if (!$product_id || !current_user_can('edit_post', $product_id)) {
                wp_send_json_error(array('msg' => esc_html__('You do not have permission to edit this product.', 'storelly-product-builder-for-woocommerce')), 403);
            }
            $current = (int) get_post_meta($product_id, '_spbwc_option_id', true);
            delete_post_meta($product_id, '_spbwc_option_id');
            if ($current) {
                $this->spbwc_set_option_product_membership($current, $product_id, false);
                $this->spbwc_flush_option_caches($current);
            } else {
                $this->spbwc_flush_option_caches();
            }
            wp_send_json_success();
        }

        public function spbwc_save_product_option($post_id) {
            if (
                !isset($_POST['pc_box_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['pc_box_nonce'])), 'pc_box')
                || !(current_user_can('administrator') || current_user_can('shop_manager'))
            ) {
                return $post_id;
            }
            if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
                return $post_id;
            }
            $post_type = isset( $_POST['post_type'] ) ? sanitize_text_field( wp_unslash( $_POST['post_type'] ) ) : '';
            if ('page' == $post_type) {
                if (!current_user_can('edit_page', $post_id)) {
                    return $post_id;
                }
            } else {
                if (!current_user_can('edit_post', $post_id)) {
                    return $post_id;
                }
            }
            if (isset($_POST['_storelly_pb_enable'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in surrounding save_post handler.
                $enable = sanitize_text_field( wp_unslash( $_POST['_storelly_pb_enable'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in surrounding save_post handler.
                update_post_meta($post_id, '_storelly_pb_enable', $enable);
            }
            if (isset($_POST['_spbwc_enable_quote'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in surrounding save_post handler.
                $enable_quote = sanitize_text_field( wp_unslash( $_POST['_spbwc_enable_quote'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in surrounding save_post handler.
                update_post_meta($post_id, '_spbwc_enable_quote', $enable_quote);
            }
            if (isset($_POST['_spbwc_quote_display_mode'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in surrounding save_post handler.
                $display_mode = sanitize_key( wp_unslash( $_POST['_spbwc_quote_display_mode'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in surrounding save_post handler.
                if ( ! in_array( $display_mode, array( 'both', 'replace', 'quote_only' ), true ) ) {
                    $display_mode = '';
                }
                update_post_meta($post_id, '_spbwc_quote_display_mode', $display_mode);
            }
        }
        public function spbwc_hidden_custom_order_item_metada($order_items) {
            $order_items[] = '_pcpb_option_price';
            $order_items[] = '_pcpb_field';
            $order_items[] = '_pcpb_options';
            $order_items[] = '_pcpb_original_price';
            $order_items[] = '_pcpb_folder';
            $order_items[] = '_pcpb_pdf_status';
            $order_items[] = '_pcpb_preview_downloads';
            return $order_items;
        }
        public function spbwc_admin_order_item_thumbnail($image = "", $item_id = "", $item = "") {
            if (!$item_id) {
                return  $image;
            }
            $option_price = wc_get_order_item_meta($item_id, '_pcpb_option_price', false);
            if ($option_price) {
                $option_price = maybe_unserialize($option_price);
                if (isset($option_price[0]) && $option_price[0]['cart_image']) {
                    $size = 'shop_thumbnail';
                    $dimensions = wc_get_image_size($size);
                    $image = '<img src="' . $option_price[0]['cart_image']
                        . '" width="' . esc_attr($dimensions['width'])
                        . '" height="' . esc_attr($dimensions['height'])
                        . '" class="pcpb-thumbnail woocommerce-placeholder wp-post-image" />';
                }
            }
            return $image;
        }
        public function spbwc_add_google_font() {
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error(
                    array(
                        'mes'  => esc_html__( 'You do not have permission to add font!', 'storelly-product-builder-for-woocommerce' ),
                        'flag' => 0,
                    )
                );
            }

            $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
            if ( ! $nonce || ! wp_verify_nonce( $nonce, 'spbwc_update_fonts' ) ) {
                wp_die( esc_html__( 'Security error.', 'storelly-product-builder-for-woocommerce' ) );
            }

            $data    = array(
                'mes'  => esc_html__( 'You do not have permission to add font!', 'storelly-product-builder-for-woocommerce' ),
                'flag' => 0,
            );
            $gg_fonts = array();
            if ( ! isset( $_POST['fonts'] ) ) {
                wp_die( esc_html__( 'Empty data.', 'storelly-product-builder-for-woocommerce' ) );
            } else {
                $fonts_raw = wp_unslash( $_POST['fonts'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON string decoded and individual font properties sanitized below.
                $fonts     = json_decode( $fonts_raw );
                if ( empty( $fonts ) || ! is_array( $fonts ) ) {
                    die('Empty data');
                }

                $all_fonts_json = SPBWC_Storelly_IO::spbwc_get_local_file_contents( SPBWC_PB_DATA_CONFIG_DIR . 'google-fonts-ttf.json' );
                $all_fonts      = ( false !== $all_fonts_json ) ? json_decode( $all_fonts_json ) : null;
                $all_fonts_list = isset( $all_fonts->items ) ? $all_fonts->items : array();

                foreach ( $fonts as $key => $font ) {
                    $font_name = isset( $font->name ) ? sanitize_text_field( $font->name ) : '';
                    if ( '' === $font_name ) {
                        continue;
                    }

                    $subset = 'all';
                    $file   = array( 'r' => 1 );
                    foreach ( $all_fonts_list as $f ) {
                        if ( isset( $f->family ) && $font_name === $f->family ) {
                            $subset = isset( $f->subsets[0] ) ? sanitize_text_field( $f->subsets[0] ) : 'all';
                            if ( isset( $f->files->regular ) ) {
                                $file['r'] = esc_url_raw( $f->files->regular );
                            } else {
                                $file_regular = reset( $f->files );
                                $file['r']    = is_string( $file_regular ) ? esc_url_raw( $file_regular ) : '';
                            }
                            if ( isset( $f->files->italic ) ) {
                                $file['i'] = esc_url_raw( $f->files->italic );
                            }
                            if ( isset( $f->files->{'700'} ) ) {
                                $file['b'] = esc_url_raw( $f->files->{'700'} );
                            }
                            if ( isset( $f->files->{'700italic'} ) ) {
                                $file['bi'] = esc_url_raw( $f->files->{'700italic'} );
                            }
                            break;
                        }
                    }
                    $gg_fonts[] = array(
                        'id'     => absint( $key ),
                        'name'   => $font_name,
                        'alias'  => $font_name,
                        'type'   => 'google',
                        'subset' => $subset,
                        'file'   => $file,
                        'cat'    => array( '99' ),
                    );
                }
            }
            $path_font      = SPBWC_PB_FONT_DIR . '/googlefonts.json';
            file_put_contents($path_font, wp_json_encode($gg_fonts));
            $data['mes']    = esc_html__('The google fonts have been added successfully!', 'storelly-product-builder-for-woocommerce');
            $data['flag']   = 1;
            echo wp_json_encode($data);
            wp_die();
        }

        /**
         * AJAX: Upload a custom font file (TTF / OTF / WOFF / WOFF2).
         * Uses move_uploaded_file() directly (bypasses wp_handle_upload MIME
         * restrictions that reject font files in WordPress 5.8+).
         * Stores font metadata in wp_options key spbwc_custom_fonts.
         */
        public function spbwc_upload_custom_font() {
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
            if ( ! $nonce || ! wp_verify_nonce( $nonce, 'spbwc_custom_font_upload' ) ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Security check failed.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            // Validate file present
            // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Server-generated upload tmp path, validated via is_uploaded_file(); not user text.
            if ( empty( $_FILES['font_file'] ) ||
                 empty( $_FILES['font_file']['tmp_name'] ) ||
                 ! is_uploaded_file( $_FILES['font_file']['tmp_name'] ) ) {
                wp_send_json_error( array( 'message' => esc_html__( 'No file received. Please try again.', 'storelly-product-builder-for-woocommerce' ) ) );
            }
            // phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

            // Check for PHP upload errors
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- $_FILES error index is always set on upload; value cast to int.
            if ( UPLOAD_ERR_OK !== (int) $_FILES['font_file']['error'] ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Upload error. Check PHP upload_max_filesize / post_max_size.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            // Validate extension (whitelist only — no MIME sniffing needed for fonts)
            $allowed_ext = array( 'ttf', 'otf', 'woff', 'woff2' );
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $raw_name = isset( $_FILES['font_file']['name'] ) ? $_FILES['font_file']['name'] : 'font';
            $safe_name_base = sanitize_file_name( $raw_name );
            $ext = strtolower( pathinfo( $safe_name_base, PATHINFO_EXTENSION ) );

            if ( ! in_array( $ext, $allowed_ext, true ) ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Invalid file type. Allowed: TTF, OTF, WOFF, WOFF2.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            // Prepare upload directory: wp-content/uploads/storelly-fonts/
            $upload_dir = wp_upload_dir();
            $fonts_dir  = trailingslashit( $upload_dir['basedir'] ) . 'storelly-fonts/';
            $fonts_url  = trailingslashit( $upload_dir['baseurl'] ) . 'storelly-fonts/';

            if ( ! file_exists( $fonts_dir ) ) {
                if ( ! wp_mkdir_p( $fonts_dir ) ) {
                    wp_send_json_error( array( 'message' => esc_html__( 'Could not create upload directory.', 'storelly-product-builder-for-woocommerce' ) ) );
                }
                // Protect directory with a blank index
                file_put_contents( $fonts_dir . 'index.php', '<?php // Silence is golden.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
            }

            // Generate unique filename and move the file
            require_once ABSPATH . 'wp-admin/includes/file.php';
            $unique_name = wp_unique_filename( $fonts_dir, $safe_name_base );
            $target_path = $fonts_dir . $unique_name;

            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, Generic.PHP.ForbiddenFunctions.Found -- Upload fully validated above (manage_options cap + nonce + is_uploaded_file + extension whitelist + unique filename in a protected dir); wp_handle_upload() rejects font MIME types on WP 5.8+, so a direct guarded move is required.
            if ( ! move_uploaded_file( $_FILES['font_file']['tmp_name'], $target_path ) ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Failed to save file. Check server write permissions.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            // Sanitize metadata
            $font_name = isset( $_POST['font_name'] ) ? sanitize_text_field( wp_unslash( $_POST['font_name'] ) ) : '';
            if ( empty( $font_name ) ) {
                $font_name = ucwords( str_replace( array( '-', '_' ), ' ', pathinfo( $safe_name_base, PATHINFO_FILENAME ) ) );
            }

            $allowed_cat = array( 'serif', 'sans-serif', 'display', 'handwriting', 'monospace' );
            $category    = isset( $_POST['category'] ) ? sanitize_text_field( wp_unslash( $_POST['category'] ) ) : 'sans-serif';
            if ( ! in_array( $category, $allowed_cat, true ) ) {
                $category = 'sans-serif';
            }

            // Persist
            $custom_fonts = get_option( 'spbwc_custom_fonts', array() );
            if ( ! is_array( $custom_fonts ) ) {
                $custom_fonts = array();
            }
            $new_font = array(
                'id'       => 'cf_' . uniqid(),
                'name'     => $font_name,
                'url'      => esc_url_raw( $fonts_url . $unique_name ),
                'format'   => $ext,
                'category' => $category,
            );
            $custom_fonts[] = $new_font;
            update_option( 'spbwc_custom_fonts', $custom_fonts );

            wp_send_json_success( array(
                'font'    => $new_font,
                'message' => esc_html__( 'Font uploaded successfully!', 'storelly-product-builder-for-woocommerce' ),
            ) );
        }

        /**
         * AJAX: Delete a custom font by ID.
         */
        public function spbwc_delete_custom_font() {
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
            if ( ! $nonce || ! wp_verify_nonce( $nonce, 'spbwc_custom_font_upload' ) ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Security check failed.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            $font_id = isset( $_POST['font_id'] ) ? sanitize_text_field( wp_unslash( $_POST['font_id'] ) ) : '';
            if ( empty( $font_id ) ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Invalid font ID.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            $custom_fonts = get_option( 'spbwc_custom_fonts', array() );
            if ( ! is_array( $custom_fonts ) ) {
                $custom_fonts = array();
            }
            $custom_fonts = array_values( array_filter( $custom_fonts, function( $font ) use ( $font_id ) {
                return isset( $font['id'] ) && $font['id'] !== $font_id;
            } ) );
            update_option( 'spbwc_custom_fonts', $custom_fonts );

            wp_send_json_success( array( 'message' => esc_html__( 'Font deleted.', 'storelly-product-builder-for-woocommerce' ) ) );
        }

        public function spbwc_manager_fonts() {
            // CORRECT PATTERN: Verify nonce and parameters BEFORE processing.
            // This method is read-only (displays/filters fonts), but we verify nonce when cat_id is provided for consistency.
            if (isset($_GET['cat_id'])) {
                $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
                if (empty($nonce) || !wp_verify_nonce($nonce, 'spbwc_manager_fonts_action')) {
                    wp_die(esc_html__('Security error.', 'storelly-product-builder-for-woocommerce'));
                }
            }
            
            $subsets                = SPBWC_Storelly_PB_Util::spbwc_font_subsets();
            $current_subset         = 'all';
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter parameter, nonce verified above if provided.
            $current_cat            = filter_input(INPUT_GET, "cat_id", FILTER_VALIDATE_INT);
            
            $path_font      = SPBWC_PB_FONT_DIR . '/googlefonts.json';
            if(!file_exists( $path_font )){
                $gg_fonts = [];
                file_put_contents($path_font, json_encode($gg_fonts));
            }
            $path = SPBWC_PB_FONT_DIR . '/googlefonts.json';
            $selected_fonts = SPBWC_Storelly_IO::spbwc_get_local_file_contents($path);
            if ($selected_fonts === false || $selected_fonts == '') {
                $selected_fonts = '[]';
            }
            $google_fonts_ttf_json = SPBWC_Storelly_IO::spbwc_get_local_file_contents(SPBWC_PB_DATA_CONFIG_DIR . 'google-fonts-ttf.json');
            $google_fonts_ttf = (false !== $google_fonts_ttf_json) ? json_decode($google_fonts_ttf_json, true) : array();
            $custom_fonts = get_option( 'spbwc_custom_fonts', array() );
            if ( ! is_array( $custom_fonts ) ) {
                $custom_fonts = array();
            }

            wp_register_script('storelly_manager_fonts_script', SPBWC_PB_JS_URL . 'manager-fonts.js', array('spbwc-fontfaceobserver', 'spbwc-sweetalert-js', 'spbwc-ag'), SPBWC_PB_VERSION, true);
            // storelly_pb_fonts: used by updateGoogleFont() in the Angular controller.
            wp_localize_script('storelly_manager_fonts_script', 'storelly_pb_fonts', array(
                'url'      => admin_url( 'admin-ajax.php' ),
                'nonce'    => wp_create_nonce( 'spbwc_update_fonts' ),
                'complete' => esc_html__( 'Complete!', 'storelly-product-builder-for-woocommerce' ),
            ));
            wp_localize_script('storelly_manager_fonts_script', 'storelly_manager_fonts_variable', array(
                'selected_fonts'  => $selected_fonts,
                'ggFonts'         => $google_fonts_ttf,
                'fSubsets'        => $subsets,
                'custom_fonts'    => $custom_fonts,
                'upload_nonce'    => wp_create_nonce( 'spbwc_custom_font_upload' ),
                'ajax_url'        => admin_url( 'admin-ajax.php' ),
                'i18n'            => array(
                    'upload_success'   => esc_html__( 'Font uploaded successfully!', 'storelly-product-builder-for-woocommerce' ),
                    'delete_confirm'   => esc_html__( 'Delete this font? This cannot be undone.', 'storelly-product-builder-for-woocommerce' ),
                    'delete_success'   => esc_html__( 'Font deleted.', 'storelly-product-builder-for-woocommerce' ),
                    'error_filetype'   => esc_html__( 'Invalid file type. Allowed: TTF, OTF, WOFF, WOFF2.', 'storelly-product-builder-for-woocommerce' ),
                    'error_generic'    => esc_html__( 'An error occurred. Please try again.', 'storelly-product-builder-for-woocommerce' ),
                    'drop_hint'        => esc_html__( 'Drop font file here', 'storelly-product-builder-for-woocommerce' ),
                    'uploading'        => esc_html__( 'Uploading…', 'storelly-product-builder-for-woocommerce' ),
                ),
            ));
            wp_enqueue_script("storelly_manager_fonts_script");
            include_once(SPBWC_PB_PLUGIN_DIR . 'views/manager-fonts.php');
        }
        public function spbwc_settings() {
            $storelly_pb_settings = get_option('spbwc_pb_settings');
            if (!is_array($storelly_pb_settings)) {
                $storelly_pb_settings = array();
            }
            if (!isset($storelly_pb_settings['enable_cloud2print_api'])) {
                $storelly_pb_settings['enable_cloud2print_api'] = 'yes';
            }
            $api_keys = get_option( 'spbwc_connect_api_keys', array() );
            $message = '';
            $status = '';

            // User Account tab: one-click Cart compatibility switch (block ↔ classic).
            if ( isset( $_POST['spbwc_cart_action'] ) && current_user_can( 'manage_woocommerce' ) ) {
                $cart_nonce = isset( $_POST['spbwc_cart_mode_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['spbwc_cart_mode_nonce'] ) ) : '';
                if ( ! $cart_nonce || ! wp_verify_nonce( $cart_nonce, 'spbwc_cart_mode_action' ) ) {
                    wp_die( esc_html__( 'Security error.', 'storelly-product-builder-for-woocommerce' ) );
                }
                $cart_action  = sanitize_text_field( wp_unslash( $_POST['spbwc_cart_action'] ) );
                $cart_page_id = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'cart' ) : 0;
                if ( $cart_page_id > 0 ) {
                    $current = (string) get_post_field( 'post_content', $cart_page_id );
                    if ( 'to_classic' === $cart_action && false === strpos( $current, '[woocommerce_cart]' ) ) {
                        update_option( 'spbwc_cart_block_backup', $current );
                        wp_update_post( array( 'ID' => $cart_page_id, 'post_content' => '[woocommerce_cart]' ) );
                        $message = esc_html__( 'Cart page switched to the classic shortcode.', 'storelly-product-builder-for-woocommerce' );
                        $status  = 'updated';
                    } elseif ( 'to_block' === $cart_action ) {
                        $backup  = (string) get_option( 'spbwc_cart_block_backup', '' );
                        $restore = ( '' !== $backup ) ? $backup : '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart is-loading"><!-- wp:woocommerce/filled-cart-block --><!-- wp:woocommerce/cart-items-block /--><!-- /wp:woocommerce/filled-cart-block --></div><!-- /wp:woocommerce/cart -->';
                        wp_update_post( array( 'ID' => $cart_page_id, 'post_content' => $restore ) );
                        $message = esc_html__( 'Cart page restored to the WooCommerce block.', 'storelly-product-builder-for-woocommerce' );
                        $status  = 'updated';
                    }
                }
            }

            if ( isset( $_POST['_action_storelly_settings'] ) && 'submit' === sanitize_text_field( wp_unslash( $_POST['_action_storelly_settings'] ) ) ) {
                $settings_nonce = isset( $_POST['spbwc_settings_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['spbwc_settings_nonce'] ) ) : '';
                if ( ! $settings_nonce || ! wp_verify_nonce( $settings_nonce, 'spbwc_settings_action' ) ) {
                    wp_die( esc_html__( 'Security error.', 'storelly-product-builder-for-woocommerce' ) );
                }
                $consumer_key                         = isset( $_POST['storelly_consumer_key'] ) ? sanitize_text_field( wp_unslash( $_POST['storelly_consumer_key'] ) ) : '';
                $consumer_secret                      = isset( $_POST['storelly_consumer_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['storelly_consumer_secret'] ) ) : '';

                $message        = esc_html__('Your settings have been saved.', 'storelly-product-builder-for-woocommerce');
                $status         = 'updated';
                // Cloud consent flags are owned by Connect/Disconnect & the connect-back activation
                // flow — NOT by this form (the Integration tab is now a read-only status board).
                // Only honor them here if a form actually submits them (back-compat); never default
                // to 'no' on an unrelated settings save, which would silently disconnect the store.
                if ( isset( $_POST['storelly_enable_cloud2print_api'] ) ) {
                    $storelly_pb_settings['enable_cloud2print_api'] = ( 'yes' === sanitize_text_field( wp_unslash( $_POST['storelly_enable_cloud2print_api'] ) ) ) ? 'yes' : 'no';
                }
                if ( isset( $_POST['storelly_enable_api_sync'] ) ) {
                    $storelly_pb_settings['enable_api_sync'] = ( 'yes' === sanitize_text_field( wp_unslash( $_POST['storelly_enable_api_sync'] ) ) ) ? 'yes' : 'no';
                }
                // Save-design entry points (User Account tab). Radios always submit yes/no.
                foreach ( array( 'save_on_cart', 'save_on_order', 'save_on_builder' ) as $spbwc_ep ) {
                    if ( isset( $_POST[ 'storelly_' . $spbwc_ep ] ) ) {
                        $storelly_pb_settings[ $spbwc_ep ] = ( 'no' === sanitize_text_field( wp_unslash( $_POST[ 'storelly_' . $spbwc_ep ] ) ) ) ? 'no' : 'yes';
                    }
                }
                update_option('spbwc_pb_settings', $storelly_pb_settings);
                
                // Save API keys FIRST so they are available when registering with Storelly.
                if ( '' !== $consumer_key || '' !== $consumer_secret ) {
                    $api_keys['consumer_key']    = $consumer_key;
                    $api_keys['consumer_secret'] = $consumer_secret;
                    update_option( 'spbwc_connect_api_keys', $api_keys );
                }

                // Always attempt to fetch unauth_token when credentials are provided.
                if ( ! empty( $consumer_key ) && ! empty( $consumer_secret ) ) {
                    SPBWC_Storelly_Product_Builder_API::spbwc_create_user_storelly();
                }

                // Save Printing Options.
                $po_keys = array(
                    'spbwc_number_of_decimals',
                    'spbwc_enable_rich_snippet_price',
                    'spbwc_option_display',
                    'spbwc_hide_add_cart_until_form_filled',
                    'spbwc_hide_summary_options',
                    'spbwc_float_summary_options',
                    'spbwc_hide_table_pricing',
                    'spbwc_table_pricing_type',
                    'spbwc_hide_option_swatch_label',
                    'spbwc_change_base_price_html',
                    'spbwc_hide_zero_price',
                    'spbwc_tooltip_position',
                    'spbwc_ad_sublist_position',
                    'spbwc_selector_increase_qty_btn',
                    'spbwc_display_product_option',
                    'spbwc_force_select_options',
                    'spbwc_show_options_in_archive_pages',
                    'spbwc_enable_ajax_cart',
                    'spbwc_turn_off_persistent_cart',
                    'spbwc_enable_clear_cart_button',
                    'spbwc_hide_options_in_cart',
                    'spbwc_hide_option_price_in_cart',
                    'spbwc_hide_option_price_in_order',
                );
                foreach ( $po_keys as $key ) {
                    if ( isset( $_POST[ $key ] ) ) {
                        $val = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
                        if ( 'spbwc_number_of_decimals' === $key ) {
                            $val = absint( $val );
                            if ( $val > 6 ) {
                                $val = 6;
                            }
                        }
                        update_option( $key, $val );
                    }
                }
            }
            include_once(SPBWC_PB_PLUGIN_DIR . 'views/menu-settings.php');
        }
        
        public function spbwc_global_import() {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab routing; capability is enforced by add_submenu_page + the views themselves.
            $tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'landing';

            if ( 'sample' === $tab ) {
                // Original sample-products importer — preserved unchanged.
                $global_import_admin = SPBWC_Global_Import_Admin::instance();
                $global_import_admin->render_global_import_page();
                return;
            }

            if ( 'woo' === $tab ) {
                $woo_seed_view = SPBWC_PB_PLUGIN_DIR . 'views/setup-wizard/woo-seed.php';
                if ( file_exists( $woo_seed_view ) ) {
                    include $woo_seed_view;
                    return;
                }
            }

            // Default: the wizard hub (landing).
            $landing_view = SPBWC_PB_PLUGIN_DIR . 'views/setup-wizard/landing.php';
            if ( file_exists( $landing_view ) ) {
                include $landing_view;
                return;
            }

            // Fallback for older deployments that don't yet have the new
            // landing — keep showing Sample Products so the menu never 404s.
            SPBWC_Global_Import_Admin::instance()->render_global_import_page();
        }
        
        public function spbwc_convert_svg_embed($path) {
            $svgs       = SPBWC_Storelly_IO::spbwc_get_list_files_by_type($path, 'svg', 1);
            $svg_path   = $path . '/svg';
            if (!file_exists($svg_path)) wp_mkdir_p($svg_path);
            foreach ($svgs as $svg) {
                $svg_name = pathinfo($svg, PATHINFO_BASENAME);
                $new_svg_path = $svg_path . '/' . $svg_name;
                $xdoc = new DomDocument;
                $xdoc->Load($svg);
                /* Embed images */
                $images = $xdoc->getElementsByTagName('image');
                for ($i = 0; $i < $images->length; $i++) {
                    $tagName = $xdoc->getElementsByTagName('image')->item($i);
                    $attribNode = $tagName->getAttributeNode('xlink:href');
                    $img_src = $attribNode->value;
                    if (strpos($img_src, "data:image") !== FALSE)
                        continue;
                    if (strpos($img_src, "data:img") !== FALSE)
                        continue;
                    $type = pathinfo($img_src, PATHINFO_EXTENSION);
                    $type = ($type == 'svg') ? 'svg+xml' : $type;
                    $path_image = SPBWC_Storelly_IO::spbwc_convert_url_to_path($img_src);
                    $data = SPBWC_Storelly_IO::spbwc_get_local_file_contents($path_image);
                    if (false === $data) {
                        continue;
                    }
                    $base64 = 'data:image/' . $type . ';base64,' . base64_encode($data);
                    $tagName->setAttribute('xlink:href', $base64);
                }
                /* Embed fonts */
                $text_elements = $xdoc->getElementsByTagName('text');
                for ($i = 0; $i < $text_elements->length; $i++) {
                    $tagName = $xdoc->getElementsByTagName('text')->item($i);
                    $attribNode = $tagName->getAttributeNode('font-family');
                    $font_family = $attribNode->value;
                    $font = function_exists('nbd_get_font_by_alias') ? nbd_get_font_by_alias($font_family) : false;
                    if ($font) {
                        $tagName->setAttribute('font-family', $font->name);
                    }
                }
                $new_svg = $xdoc->saveXML();
                file_put_contents($new_svg_path, $new_svg);
            }
        }
        public function spbwc_download_order_designs() {
            if ( ! current_user_can( 'upload_files' ) ) {
                wp_send_json_error( array( 'mes' => esc_html__( 'You do not have permission.', 'storelly-product-builder-for-woocommerce' ) ) );
            }
            $download_nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
            if ( ! $download_nonce || ! wp_verify_nonce( $download_nonce, 'spbwc_download_order_designs' ) ) {
                wp_send_json_error( array( 'mes' => esc_html__( 'Security error.', 'storelly-product-builder-for-woocommerce' ) ) );
            }
            $item_ids_raw = isset( $_POST['item_ids'] ) ? wp_unslash( $_POST['item_ids'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- IDs cast to integers via absint before use.
            $item_ids      = is_array($item_ids_raw) ? array_map( 'absint', $item_ids_raw ) : array();
            $order_id      = isset($_POST['order_id']) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
            $type_download = isset($_POST['type_download']) ? sanitize_text_field( wp_unslash( $_POST['type_download'] ) ) : '';
            $files = array();
            $option_name = array();
            $order_item_names = array();
            if ($order_id) {
                $order = wc_get_order($order_id);
                if ($order) {
                    foreach ($order->get_items() as $loop_item_id => $order_item) {
                        $order_item_names[$loop_item_id] = $order_item->get_name();
                    }
                }
            }
            // Cloud capability gate (F2): print-ready PDF export needs a Cloud plan.
            // Free stores still get one file: a watermarked preview built on their own
            // server (SPBWC_Local_PDF), with a prompt to unlock the print-ready version.
            $watermarked = in_array( $type_download, array( 'pdf', 'pdf-preview' ), true )
                && class_exists( 'SPBWC_License_Manager' )
                && ! SPBWC_License_Manager::can( 'cloud_pdf' );
            $unlock_url  = admin_url( 'admin.php?page=' . SPBWC_PB_LICENSE_SLUG . '&intent=cloud_pdf' );
            if ( $watermarked && class_exists( 'SPBWC_Upsell_Notice' ) ) {
                SPBWC_Upsell_Notice::note_intent( 'cloud_pdf' );
            }
            if (is_array($item_ids) && count($item_ids) > 0) {
                foreach ($item_ids as $key => $item_id) {
                    $folder = wc_get_order_item_meta($item_id, '_pcpb_folder', true);
                    $item_files = array();
                    $item_option_name = array();
                    if ($folder) {
                        $path           = SPBWC_PB_CUSTOMER_DIR . '/' . $folder;
                        if ($type_download == 'svg') {
                            $svg_path = $path . '/svg';
                            if (!file_exists($svg_path)) { // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- folder comes from order item meta written by the plugin, not from the request.
                                $this->spbwc_convert_svg_embed($path);
                            }
                            $item_files = SPBWC_Storelly_IO::spbwc_get_list_files_by_type($svg_path, 'svg', 1);
                        } else if ($type_download == 'png') {
                            $item_files = SPBWC_Storelly_IO::spbwc_get_list_files_by_type($path, 'png', 1);
                        } else if ($type_download == 'png-preview') {
                            $item_files = SPBWC_Storelly_IO::spbwc_get_list_files_by_type($path . '/preview', 'png', 1);
                        } else if ($watermarked) {
                            $item_files = SPBWC_Local_PDF::render($folder);
                        } else if ($type_download == 'pdf') {
                            $item_files = SPBWC_Storelly_Export_PDF::spbwc_export_pdf($folder, false);
                        } else if ($type_download == 'pdf-preview') {
                            $item_files = SPBWC_Storelly_Export_PDF::spbwc_export_pdf($folder, true);
                        }
                        // Cloud gate may return a WP_Error; never let it reach count().
                        if ( is_wp_error( $item_files ) ) {
                            $item_files = array();
                        }
                    }
                    if (count($item_files)) {
                        foreach ($item_files as $item_file) {
                            $order_item_name = isset($order_item_names[$item_id]) ? $order_item_names[$item_id] : '';
                            $file_name  = pathinfo($item_file, PATHINFO_FILENAME);
                            $item_option_name[] = $order_item_name  ? $order_item_name . '_' . $key . '_' . $file_name : $order_id . '_' . $item_id  . '_' . $file_name;
                        }
                        $option_name = array_merge($option_name, $item_option_name);
                        $files = array_merge($files, $item_files);
                    }
                }
            }
            $zip_files = array();
            if (count($files) > 0) {
                foreach ($files as $key => $file) {
                    $zip_files[] = $file;
                }
            }
            $response = array(
                'flag' => 0,
                'file' => '',
                'options' => $option_name
            );
            if (!count($zip_files)) {
                $response['flag'] = 0;
                if ($watermarked) {
                    // The preview could not be built (e.g. no GD): fall back to the plain upsell.
                    $response['locked']     = 1;
                    $response['cap']        = 'cloud_pdf';
                    $response['mes']        = esc_html__( 'Print-ready PDF needs a Cloud plan.', 'storelly-product-builder-for-woocommerce' );
                    $response['unlock_url'] = esc_url_raw( $unlock_url );
                }
                echo wp_json_encode($response);
                wp_die();
            } else {
                // A different name from the clean download, so a watermarked file is never served as one.
                $zip_name = $order_id . '_' . $type_download . ($watermarked ? '-watermarked' : '') . '.zip';
                $pathZip = SPBWC_PB_DATA_DIR . '/download/' . $zip_name;
                $urlZip = SPBWC_PB_DATA_URL . '/download/' . $zip_name;
                if (SPBWC_Storelly_PB_Util::spbwc_zip_files($zip_files, $pathZip, $option_name)) {
                    $response['flag'] = 1;
                    $response['file'] = $urlZip;
                    if ($watermarked) {
                        $response['watermarked'] = 1;
                        $response['mes']         = esc_html__( 'Preview PDF created, with a Storelly watermark. The clean, print-ready PDF needs Storelly Cloud.', 'storelly-product-builder-for-woocommerce' );
                        $response['unlock_url']  = esc_url_raw( $unlock_url );
                        $response['unlock_label'] = esc_html__( 'Unlock print-ready PDF', 'storelly-product-builder-for-woocommerce' );
                    }
                }
            }
            echo wp_json_encode($response); // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON built from server-side paths and escaped strings.
            wp_die();
        }

        // ============================================================
        //  Overview Page
        // ============================================================

        /**
         * Render the Overview dashboard page.
         * Shows general stats (products, pricing options, orders, quotes) and license status.
         */
        public function spbwc_overview() {
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_die( esc_html__( 'You do not have permission to access this page.', 'storelly-product-builder-for-woocommerce' ) );
            }

            // --- Local WooCommerce / WordPress counts ---
            global $wpdb; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
            $table_options    = $wpdb->prefix . 'storelly_product_builder_options';
            $total_pricing    = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table_options}" ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prefix-only custom table name.
            $total_products   = (int) wp_count_posts( 'product' )->publish;

            // WooCommerce orders (all statuses)
            $total_orders = 0;
            if ( function_exists( 'wc_get_orders' ) ) {
                $count_query = $wpdb->get_var( // phpcs:ignore WordPress.DB
                    "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type='shop_order' AND post_status != 'trash'"
                );
                $total_orders = $count_query ? (int) $count_query : 0;
            }

            // Quote requests are stored as spbwc_quote CPT posts (B2B quote
            // redesign). Count every quote status.
            $total_quotes = 0;
            if ( class_exists( 'SPBWC_Quote' ) ) {
                $quote_counts = (array) wp_count_posts( SPBWC_Quote::POST_TYPE );
                foreach ( array_keys( SPBWC_Quote::statuses() ) as $quote_status ) {
                    $total_quotes += isset( $quote_counts[ $quote_status ] ) ? (int) $quote_counts[ $quote_status ] : 0;
                }
            }

            // --- Customer design activity (M14) ---
            $spbwc_saved_total = 0;
            if ( post_type_exists( 'spbwc_saved_design' ) ) {
                $spbwc_saved_counts = (array) wp_count_posts( 'spbwc_saved_design' );
                $spbwc_saved_total  = isset( $spbwc_saved_counts['publish'] ) ? (int) $spbwc_saved_counts['publish'] : 0;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight admin dashboard count.
            $spbwc_saved_authors = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT post_author) FROM {$wpdb->posts} WHERE post_type='spbwc_saved_design' AND post_status='publish'" );
            // Order line items that carry a builder design (HPOS-safe — line items stay in
            // woocommerce_order_itemmeta regardless of order storage).
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight admin dashboard count.
            $spbwc_design_items   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE meta_key='_pcpb_folder' AND meta_value<>''" );
            $spbwc_preview_dls    = (int) get_option( 'spbwc_preview_download_count', 0 );
            $spbwc_recent_saved   = get_posts( array(
                'post_type'   => 'spbwc_saved_design',
                'post_status' => 'publish',
                'numberposts' => 5,
                'orderby'     => 'date',
                'order'       => 'DESC',
            ) );
            $spbwc_design_activity = array(
                'saved_total'   => $spbwc_saved_total,
                'saved_authors' => $spbwc_saved_authors,
                'design_items'  => $spbwc_design_items,
                'preview_dls'   => $spbwc_preview_dls,
                'recent'        => $spbwc_recent_saved,
            );

            // --- Remote (Storelly) stats overlay ---
            // Cache only: the API call moved to the spbwc_overview_stats AJAX (A11), so a
            // slow or unreachable Storelly never holds up this page.
            $remote_stats = SPBWC_License_Manager::get_cached_overview_stats();

            // --- License info ---
            $license = SPBWC_License_Manager::get_current_license();

            // Auto-first (M4): when an engaged merchant lands on the Welcome
            // dashboard, quietly stage their existing Woo variable products
            // into pending (published=0) option sets in the background. Runs
            // at most once; the heavy scan happens off-request via Action
            // Scheduler. No-op when there's nothing to migrate.
            if ( class_exists( 'SPBWC_Onboarding' ) && SPBWC_Onboarding::is_welcome_mode()
                && class_exists( 'SPBWC_Woo_Prepare' ) ) {
                SPBWC_Woo_Prepare::instance()->maybe_schedule();
            }

            include_once( SPBWC_PB_PLUGIN_DIR . 'views/overview.php' );
        }

        /**
         * AJAX: fetch the Storelly overview stats after the Overview page has
         * painted (A11). The result is cached by get_overview_stats().
         * wp_ajax_spbwc_overview_stats
         */
        public function spbwc_overview_stats() {
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( null, 403 );
            }
            check_ajax_referer( 'spbwc_overview_stats', 'nonce' );
            $stats = SPBWC_License_Manager::get_overview_stats();
            if ( is_wp_error( $stats ) ) {
                wp_send_json_error( array( 'code' => $stats->get_error_code() ) );
            }
            wp_send_json_success( array(
                'products' => number_format_i18n( (int) $stats['total_products'] ),
                'orders'   => number_format_i18n( (int) $stats['total_orders'] ),
                'quotes'   => number_format_i18n( (int) $stats['total_quotes'] ),
            ) );
        }

        // ============================================================
        //  License Page
        // ============================================================

        /**
         * Render the License management page.
         * Shows available packages and the user's current active plan.
         */
        public function spbwc_license_page() {
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_die( esc_html__( 'You do not have permission to access this page.', 'storelly-product-builder-for-woocommerce' ) );
            }

            $license       = SPBWC_License_Manager::get_current_license();
            $packages      = SPBWC_License_Manager::get_packages();
            $nonce         = wp_create_nonce( 'spbwc_license_action' );
            $connect_nonce = wp_create_nonce( 'spbwc_cloud_connect' );
            $connected     = class_exists( 'SPBWC_Cloud_Connect' ) && SPBWC_Cloud_Connect::is_connected();

            // Manual API-key link (moved here from Settings ▸ Integration). The view shows these in
            // the collapsed Advanced section; saving goes through the spbwc_save_api_keys AJAX.
            $apikeys       = maybe_unserialize( get_option( 'spbwc_connect_api_keys' ) );
            $apikeys       = is_array( $apikeys ) ? $apikeys : array();
            $sid           = isset( $apikeys['consumer_key'] ) ? (string) $apikeys['consumer_key'] : '';
            $secret        = isset( $apikeys['consumer_secret'] ) ? (string) $apikeys['consumer_secret'] : '';
            $unauth_token  = isset( $apikeys['unauth_token'] ) ? (string) $apikeys['unauth_token'] : '';
            $api_log       = isset( $apikeys['log'] ) ? (string) $apikeys['log'] : '';
            $storelly_username = isset( $apikeys['username'] ) ? (string) $apikeys['username'] : '';
            $keys_nonce    = wp_create_nonce( 'spbwc_save_api_keys' );

            // One-time welcome banner shown right after a successful connect:
            // the connect AJAX redirects back with ?spbwc_welcome=1. Display-only flag.
            $just_connected = $connected && isset( $_GET['spbwc_welcome'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag, no state change.

            include_once( SPBWC_PB_PLUGIN_DIR . 'views/license.php' );
        }

        // ============================================================
        //  AJAX: Activate License Key
        // ============================================================

        /**
         * AJAX handler: activate a license key entered by the admin.
         * wp_ajax_spbwc_license_activate
         */
        public function spbwc_license_activate() {
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Permission denied.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
            if ( ! wp_verify_nonce( $nonce, 'spbwc_license_action' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Security check failed.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            $key = isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : '';
            $result = SPBWC_License_Manager::activate_key( $key );

            if ( $result['success'] ) {
                wp_send_json_success( $result );
            } else {
                wp_send_json_error( $result );
            }
        }

        // ============================================================
        //  AJAX: Sync License from Server
        // ============================================================

        /**
         * AJAX handler: manually trigger a license sync from the Storelly server.
         * wp_ajax_spbwc_license_sync
         */
        public function spbwc_license_sync() {
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Permission denied.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
            if ( ! wp_verify_nonce( $nonce, 'spbwc_license_action' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Security check failed.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            $result = SPBWC_License_Manager::sync_from_api();

            if ( is_wp_error( $result ) ) {
                $msg = __( 'Could not connect to the license server. The Free plan is shown temporarily until sync succeeds.', 'storelly-product-builder-for-woocommerce' );
                if ( defined( 'WP_DEBUG' ) && WP_DEBUG && $result->get_error_message() ) {
                    $msg .= ' ' . $result->get_error_message();
                }
                wp_send_json_error( array( 'msg' => $msg ) );
            }

            $license = SPBWC_License_Manager::get_current_license();
            wp_send_json_success( array(
                'msg'          => esc_html__( 'License synced successfully.', 'storelly-product-builder-for-woocommerce' ),
                'package_name' => $license['package_name'],
                'status'       => $license['status'],
                'expires_at'   => $license['expires_at'],
            ) );
        }

        // ============================================================
        //  AJAX: Save raw API keys (manual link — Account & Plan ▸ Advanced)
        // ============================================================

        /**
         * AJAX handler: store the SID + Secret the admin pasted to link this store
         * manually, then attempt to fetch the unauth token. Mirrors the old Settings
         * form path (spbwc_settings) but lives on the Account & Plan page now.
         * wp_ajax_spbwc_save_api_keys
         */
        public function spbwc_save_api_keys() {
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Permission denied.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
            if ( ! wp_verify_nonce( $nonce, 'spbwc_save_api_keys' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Security check failed.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            $consumer_key    = isset( $_POST['consumer_key'] ) ? sanitize_text_field( wp_unslash( $_POST['consumer_key'] ) ) : '';
            $consumer_secret = isset( $_POST['consumer_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['consumer_secret'] ) ) : '';

            if ( '' === $consumer_key || '' === $consumer_secret ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Please paste both the SID and the Secret.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            $api_keys = maybe_unserialize( get_option( 'spbwc_connect_api_keys' ) );
            if ( ! is_array( $api_keys ) ) {
                $api_keys = array();
            }
            $api_keys['consumer_key']    = $consumer_key;
            $api_keys['consumer_secret'] = $consumer_secret;
            update_option( 'spbwc_connect_api_keys', $api_keys );

            // Validate the pair + fetch the unauth token (phones home only now, with explicit user action).
            if ( class_exists( 'SPBWC_Storelly_Product_Builder_API' ) && is_callable( array( 'SPBWC_Storelly_Product_Builder_API', 'spbwc_create_user_storelly' ) ) ) {
                SPBWC_Storelly_Product_Builder_API::spbwc_create_user_storelly();
            }

            wp_send_json_success( array(
                'msg' => esc_html__( 'API keys saved and store linked.', 'storelly-product-builder-for-woocommerce' ),
            ) );
        }

        /**
         * AJAX — render the pricing-option grid for the list page.
         *
         * Returns rendered HTML (card grid + pagination + count) so the
         * JS can swap the DOM without a full reload. Used by toolbar tabs,
         * search input (debounced) and paginator arrows.
         */
        // ── REST API routes ─────────────────────────────────────────────────
        /**
         * Register WP REST API routes for the Pricing Options admin page.
         * The /options-grid endpoint is GET-only and requires manage_options.
         * It replaces the admin-ajax.php handler for the grid re-render because
         * the REST API bootstrap skips admin-specific hooks, saving ~100-200 ms
         * compared to admin-ajax.php on every filter/paginate request.
         */
        public function spbwc_register_rest_routes() {
            register_rest_route(
                'spbwc/v1',
                '/options-grid',
                array(
                    'methods'             => WP_REST_Server::READABLE, // GET
                    'callback'            => array( $this, 'spbwc_rest_get_options_grid' ),
                    // Nonce verified automatically via X-WP-Nonce header.
                    'permission_callback' => function () {
                        return current_user_can( 'manage_options' );
                    },
                    'args'                => array(
                        'paged'         => array(
                            'type'              => 'integer',
                            'default'           => 1,
                            'minimum'           => 1,
                            'sanitize_callback' => 'absint',
                        ),
                        'status_filter' => array(
                            'type'              => 'string',
                            'default'           => '',
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        's'             => array(
                            'type'              => 'string',
                            'default'           => '',
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'orderby'       => array(
                            'type'    => 'string',
                            'default' => 'modified',
                            'enum'    => array( 'id', 'title', 'modified', 'created' ),
                        ),
                        'order'         => array(
                            'type'    => 'string',
                            'default' => 'DESC',
                            'enum'    => array( 'ASC', 'DESC' ),
                        ),
                    ),
                )
            );
        }

        /**
         * REST callback — GET /wp-json/spbwc/v1/options-grid.
         * Authentication via X-WP-Nonce: <wp_rest nonce>.
         *
         * @param WP_REST_Request $request Incoming REST request.
         * @return WP_REST_Response
         */
        public function spbwc_rest_get_options_grid( WP_REST_Request $request ) {
            $spbwc_t0      = microtime( true );
            $paged         = max( 1, (int) $request->get_param( 'paged' ) );
            $status_filter = sanitize_text_field( (string) $request->get_param( 'status_filter' ) );
            $search        = sanitize_text_field( (string) $request->get_param( 's' ) );
            $allowed_by    = array( 'id', 'title', 'modified', 'created' );
            $raw_orderby   = (string) $request->get_param( 'orderby' );
            $orderby       = in_array( $raw_orderby, $allowed_by, true ) ? $raw_orderby : 'modified';
            $order         = strtoupper( (string) $request->get_param( 'order' ) ) === 'ASC' ? 'ASC' : 'DESC';

            $result = $this->spbwc_build_grid_response( $paged, $status_filter, $search, $orderby, $order );
            $data   = $result['data'];

            if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                $data['_timing'] = array(
                    'source'     => $result['from_cache'] ? 'transient' : 'live',
                    'handler_ms' => round( ( microtime( true ) - $spbwc_t0 ) * 1000 ),
                    'db_ms'      => $result['db_ms'],
                    'render_ms'  => $result['render_ms'],
                );
            }

            return new WP_REST_Response( $data, 200 );
        }

        /**
         * Legacy admin-ajax.php handler — kept for backwards compatibility.
         * New code should use the REST endpoint (spbwc_rest_get_options_grid).
         */
        public function spbwc_list_options_html() {
            $spbwc_t0 = microtime( true );
            check_ajax_referer( 'spbwc_options_list_nonce', 'nonce' );
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Forbidden.', 'storelly-product-builder-for-woocommerce' ) ), 403 );
            }

            $paged         = isset( $_POST['paged'] ) ? max( 1, absint( $_POST['paged'] ) ) : 1;
            $status_filter = isset( $_POST['status_filter'] ) ? sanitize_text_field( wp_unslash( $_POST['status_filter'] ) ) : '';
            $search        = isset( $_POST['s'] ) ? sanitize_text_field( wp_unslash( $_POST['s'] ) ) : '';
            $allowed_by    = array( 'id', 'title', 'modified', 'created' );
            $raw_by        = isset( $_POST['orderby'] ) ? sanitize_key( wp_unslash( $_POST['orderby'] ) ) : 'modified';
            $orderby       = in_array( $raw_by, $allowed_by, true ) ? $raw_by : 'modified';
            $order         = ( isset( $_POST['order'] ) && strtoupper( sanitize_text_field( wp_unslash( $_POST['order'] ) ) ) === 'ASC' ) ? 'ASC' : 'DESC';

            $result = $this->spbwc_build_grid_response( $paged, $status_filter, $search, $orderby, $order );
            $data   = $result['data'];

            if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                $data['_timing'] = array(
                    'source'     => $result['from_cache'] ? 'transient' : 'live',
                    'handler_ms' => round( ( microtime( true ) - $spbwc_t0 ) * 1000 ),
                    'db_ms'      => $result['db_ms'],
                    'render_ms'  => $result['render_ms'],
                );
            }

            wp_send_json_success( $data );
        }

        /**
         * Core rendering logic shared by both the AJAX handler and the REST
         * endpoint.  Handles transient caching, DB query, term-cache priming,
         * and HTML rendering.
         *
         * @param int    $paged         Current page number.
         * @param string $status_filter Status filter ('published'|'draft'|'').
         * @param string $search        Search query string.
         * @param string $orderby       Column to sort by.
         * @param string $order         Sort direction ('ASC'|'DESC').
         * @return array {
         *   data       => array  — the JSON response payload,
         *   from_cache => bool   — whether data came from transient,
         *   db_ms      => int    — DB query time in ms (0 on cache hit),
         *   render_ms  => int    — HTML render time in ms (0 on cache hit),
         * }
         */
        private function spbwc_build_grid_response( $paged, $status_filter, $search, $orderby, $order ) {
            // ── Transient cache ───────────────────────────────────────────────
            // Key is user-specific so different users don't share rendered nonces.
            // Invalidated automatically by spbwc_flush_option_caches() on any write.
            $cache_key = 'spbwc_product_builder_grid_u' . get_current_user_id()
                       . '_' . substr( md5( $paged . $status_filter . $search . $orderby . $order ), 0, 16 );
            $cached = get_transient( $cache_key );
            if ( false !== $cached ) {
                return array( 'data' => $cached, 'from_cache' => true, 'db_ms' => 0, 'render_ms' => 0 );
            }

            // Project params into $_REQUEST/$_GET so the legacy WP_List_Table
            // helpers (which read from super-globals) pick them up correctly.
            $_REQUEST['paged']         = $paged;
            $_REQUEST['status_filter'] = $status_filter;
            $_REQUEST['s']             = $search;
            $_REQUEST['orderby']       = $orderby;
            $_REQUEST['order']         = $order;
            $_GET['paged']             = $paged;
            $_GET['status_filter']     = $status_filter;
            $_GET['s']                 = $search;
            $_GET['orderby']           = $orderby;
            $_GET['order']             = $order;

            // WP_List_Table::__construct() calls convert_to_screen(), which lives in
            // wp-admin/includes/template.php — a file that admin.php / admin-ajax.php
            // load automatically but the REST API bootstrap does NOT.
            //
            // Loading all of template.php here is dangerous (it registers hooks and
            // expects full admin context), so instead we:
            //   1. Ensure WP_Screen class is loaded (class-wp-screen.php).
            //   2. Load screen.php for get_column_headers() / get_hidden_columns()
            //      which WP_List_Table display methods call internally.
            //   3. Define a minimal convert_to_screen() shim — the real function is
            //      just a thin wrapper around WP_Screen::get() (template.php:2696).
            if ( ! class_exists( 'WP_Screen' ) ) {
                require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
            }
            if ( ! function_exists( 'get_column_headers' ) ) {
                require_once ABSPATH . 'wp-admin/includes/screen.php';
            }
            if ( ! function_exists( 'convert_to_screen' ) ) {
                /**
                 * Minimal shim for convert_to_screen() used by WP_List_Table::__construct().
                 * The real function lives in wp-admin/includes/template.php and simply
                 * delegates to WP_Screen::get() after a class-exists guard.
                 *
                 * @param string|WP_Screen|null $hook_name Hook name or screen object.
                 * @return WP_Screen
                 */
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Polyfill must use the exact core function name expected by WP_List_Table; guarded by function_exists().
                function convert_to_screen( $hook_name ) {
                    return WP_Screen::get( $hook_name );
                }
            }

            if ( ! class_exists( 'SPBWC_Storelly_Options_List_Table' ) ) {
                require_once SPBWC_PB_PLUGIN_DIR . 'includes/options/fields-list-table.php';
            }
            $list       = new SPBWC_Storelly_Options_List_Table();
            $t_before_db = microtime( true );
            $list->spbwc_prepare_items();
            $t_after_db  = microtime( true );

            $per_page    = 10;
            $total       = isset( $list->_pagination_args['total_items'] )
                ? (int) $list->_pagination_args['total_items']
                : (int) SPBWC_Storelly_Options_List_Table::spbwc_record_count();
            $total_pages = max( 1, (int) ceil( $total / $per_page ) );
            $counts      = SPBWC_Storelly_Options_List_Table::spbwc_count_all_statuses();
            $nonce       = wp_create_nonce( 'spbwc_options_nonce' );

            // ── Bulk-prime WP term object-cache (eliminates N+1 queries) ─────
            $all_cat_ids = array();
            foreach ( $list->items as $_row ) {
                if ( ! empty( $_row['product_cats'] ) ) {
                    $_cats = maybe_unserialize( $_row['product_cats'] );
                    if ( is_array( $_cats ) ) {
                        foreach ( array_slice( $_cats, 0, 3 ) as $_cid ) {
                            $all_cat_ids[] = absint( $_cid );
                        }
                    }
                }
            }
            if ( $all_cat_ids ) {
                _prime_term_caches( array_unique( $all_cat_ids ) );
            }

            // ── Render HTML ───────────────────────────────────────────────────
            ob_start();
            if ( ! empty( $list->items ) ) {
                echo '<div class="spbwc-options-grid" id="spbwc-options-grid">';
                foreach ( $list->items as $row ) {
                    $title  = $row['title'];
                    $pub    = (int) $row['published'];
                    $id_int = absint( $row['id'] );

                    $parsed_fields = ! empty( $row['fields'] ) && is_string( $row['fields'] )
                        ? maybe_unserialize( $row['fields'] )
                        : ( is_array( $row['fields'] ) ? $row['fields'] : array() );

                    $count  = SPBWC_Storelly_Options_List_Table::spbwc_count_fields( $parsed_fields );
                    $accent = SPBWC_Storelly_PB_Util::spbwc_option_color( $title );

                    $cat_html = '';
                    if ( ! empty( $row['product_cats'] ) ) {
                        $cats      = maybe_unserialize( $row['product_cats'] );
                        $cat_names = array();
                        if ( is_array( $cats ) ) {
                            foreach ( array_slice( $cats, 0, 3 ) as $cid ) {
                                $term = get_term( absint( $cid ), 'product_cat' );
                                if ( $term && ! is_wp_error( $term ) ) {
                                    $cat_names[] = esc_html( $term->name );
                                }
                            }
                        }
                        if ( $cat_names ) {
                            $cat_html = implode( ', ', $cat_names );
                        }
                    }

                    $edit_url = esc_url( add_query_arg( array(
                        'page'     => SPBWC_PB_BUILDER_SLUG,
                        'action'   => 'edit',
                        'id'       => absint( $row['id'] ),
                        'paged'    => $paged,
                        '_wpnonce' => $nonce,
                    ), admin_url( 'admin.php' ) ) );
                    ?>
                    <article class="spbwc-option-card"
                             data-title="<?php echo esc_attr( mb_strtolower( $title ) ); ?>"
                             data-option-id="<?php echo esc_attr( (string) $id_int ); ?>"
                             data-published="<?php echo esc_attr( (string) $pub ); ?>">
                        <a href="<?php echo esc_url( $edit_url ); ?>"
                           class="spbwc-option-card__thumb spbwc-option-card__thumb--name"
                           style="background:<?php echo esc_attr( $accent ); ?>;"
                           aria-label="<?php echo esc_attr( $title ); ?>">
                            <span class="spbwc-option-card__thumb-name"><?php echo esc_html( $title ); ?></span>
                        </a>
                        <div class="spbwc-option-card__body">
                            <div class="spbwc-option-card__header">
                                <h3 class="spbwc-option-card__title">
                                    <a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $title ); ?></a>
                                </h3>
                                <button type="button"
                                        class="spbwc-publish-toggle<?php echo 1 === $pub ? ' is-published' : ''; ?>"
                                        data-spbwc-action="toggle-publish"
                                        data-id="<?php echo esc_attr( (string) $id_int ); ?>"
                                        data-published="<?php echo esc_attr( (string) $pub ); ?>"
                                        title="<?php echo 1 === $pub ? esc_attr__( 'Unpublish', 'storelly-product-builder-for-woocommerce' ) : esc_attr__( 'Publish', 'storelly-product-builder-for-woocommerce' ); ?>"
                                        aria-pressed="<?php echo 1 === $pub ? 'true' : 'false'; ?>">
                                    <span class="dashicons dashicons-<?php echo 1 === $pub ? 'visibility' : 'hidden'; ?>" aria-hidden="true"></span>
                                    <span class="screen-reader-text"><?php echo 1 === $pub ? esc_html__( 'Unpublish', 'storelly-product-builder-for-woocommerce' ) : esc_html__( 'Publish', 'storelly-product-builder-for-woocommerce' ); ?></span>
                                </button>
                            </div>
                            <div class="spbwc-option-card__meta">
                                <?php if ( 1 === $pub ) : ?>
                                    <span class="spbwc-badge spbwc-badge--published"><?php esc_html_e( 'Published', 'storelly-product-builder-for-woocommerce' ); ?></span>
                                <?php else : ?>
                                    <span class="spbwc-badge spbwc-badge--draft"><?php esc_html_e( 'Draft', 'storelly-product-builder-for-woocommerce' ); ?></span>
                                <?php endif; ?>
                                <span class="spbwc-field-count-badge">
                                    <?php /* translators: %d: number of option fields. */ echo esc_html( sprintf( _n( '%d field', '%d fields', $count, 'storelly-product-builder-for-woocommerce' ), $count ) ); ?>
                                </span>
                            </div>
                            <?php if ( $cat_html ) : ?>
                            <div class="spbwc-option-card__cats">
                                <span class="dashicons dashicons-category" aria-hidden="true"></span>
                                <?php echo $cat_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_html per item above. ?>
                            </div>
                            <?php endif; ?>
                            <?php if ( ! empty( $row['modified'] ) ) : ?>
                            <div class="spbwc-option-card__date">
                                <span class="dashicons dashicons-clock" aria-hidden="true"></span>
                                <?php
                                /* translators: %s: time difference */
                                echo esc_html( sprintf( __( 'Updated %s ago', 'storelly-product-builder-for-woocommerce' ), human_time_diff( strtotime( $row['modified'] ), current_time( 'timestamp' ) ) ) );
                                ?>
                            </div>
                            <?php endif; ?>
                            <div class="spbwc-option-card__actions">
                                <a href="<?php echo esc_url( $edit_url ); ?>" class="spbwc-card-btn spbwc-card-btn--primary">
                                    <span class="dashicons dashicons-edit" aria-hidden="true"></span>
                                    <?php esc_html_e( 'Edit', 'storelly-product-builder-for-woocommerce' ); ?>
                                </a>
                                <button type="button"
                                        class="spbwc-card-btn"
                                        data-spbwc-action="duplicate"
                                        data-id="<?php echo esc_attr( (string) $id_int ); ?>"
                                        title="<?php esc_attr_e( 'Duplicate', 'storelly-product-builder-for-woocommerce' ); ?>">
                                    <span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
                                </button>
                                <button type="button"
                                        class="spbwc-card-btn spbwc-card-btn--danger"
                                        data-spbwc-action="trash"
                                        data-id="<?php echo esc_attr( (string) $id_int ); ?>"
                                        title="<?php esc_attr_e( 'Delete', 'storelly-product-builder-for-woocommerce' ); ?>">
                                    <span class="dashicons dashicons-trash" aria-hidden="true"></span>
                                </button>
                            </div>
                        </div>
                    </article>
                    <?php
                }
                echo '</div>';
            } else {
                echo '<div class="spbwc-block-empty">';
                echo '<span class="dashicons dashicons-search" aria-hidden="true"></span>';
                echo '<p>' . esc_html__( 'No options match your filters.', 'storelly-product-builder-for-woocommerce' ) . '</p>';
                echo '</div>';
            }
            $grid_html = ob_get_clean();
            $t_end     = microtime( true );

            $response = array(
                'grid_html'   => $grid_html,
                'total'       => $total,
                'total_pages' => $total_pages,
                'paged'       => $paged,
                'counts'      => $counts,
            );

            // Store in transient. _timing is NOT cached — it is added by the
            // caller after this method returns.
            set_transient( $cache_key, $response, 120 );

            return array(
                'data'       => $response,
                'from_cache' => false,
                'db_ms'      => round( ( $t_after_db - $t_before_db ) * 1000 ),
                'render_ms'  => round( ( $t_end - $t_after_db ) * 1000 ),
            );
        }

        /**
         * AJAX — permanently delete a pricing option (hard delete).
         */
        public function spbwc_trash_option() {
            check_ajax_referer( 'spbwc_options_list_nonce', 'nonce' );
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Forbidden.', 'storelly-product-builder-for-woocommerce' ) ), 403 );
            }
            $id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
            if ( ! $id ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Missing ID.', 'storelly-product-builder-for-woocommerce' ) ) );
            }
            if ( ! $this->spbwc_delete_option( $id ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Could not delete this option. It may have already been removed.', 'storelly-product-builder-for-woocommerce' ) ) );
            }
            wp_send_json_success( array(
                'msg'    => esc_html__( 'Option deleted.', 'storelly-product-builder-for-woocommerce' ),
                'counts' => SPBWC_Storelly_Options_List_Table::spbwc_count_all_statuses(),
            ) );
        }

        /**
         * AJAX — toggle published flag (publish/unpublish).
         */
        public function spbwc_publish_option_ajax() {
            check_ajax_referer( 'spbwc_options_list_nonce', 'nonce' );
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Forbidden.', 'storelly-product-builder-for-woocommerce' ) ), 403 );
            }
            $id    = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
            $state = isset( $_POST['published'] ) ? absint( $_POST['published'] ) : 1;
            if ( ! $id ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Missing ID.', 'storelly-product-builder-for-woocommerce' ) ) );
            }
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin toggle.
            $wpdb->update( $wpdb->prefix . 'storelly_product_builder_options', array( 'published' => $state ? 1 : 0 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
            $this->spbwc_flush_option_caches( $id );
            wp_send_json_success( array(
                'published' => $state ? 1 : 0,
                'counts'    => SPBWC_Storelly_Options_List_Table::spbwc_count_all_statuses(),
            ) );
        }

        /**
         * AJAX — duplicate a pricing option. Returns the new row id and
         * pre-rendered card markup so the JS can insert it without a reload.
         */
        public function spbwc_duplicate_option() {
            check_ajax_referer( 'spbwc_options_list_nonce', 'nonce' );
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Forbidden.', 'storelly-product-builder-for-woocommerce' ) ), 403 );
            }
            $id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
            if ( ! $id ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Missing ID.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            if ( ! class_exists( 'SPBWC_Storelly_Options_List_Table' ) ) {
                require_once SPBWC_PB_PLUGIN_DIR . 'includes/options/fields-list-table.php';
            }
            $list   = new SPBWC_Storelly_Options_List_Table();
            $new_id = $list->spbwc_copy_options( $id );
            if ( ! $new_id ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Could not duplicate the option.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            wp_send_json_success( array(
                'new_id' => (int) $new_id,
                'msg'    => esc_html__( 'Option duplicated.', 'storelly-product-builder-for-woocommerce' ),
                'counts' => SPBWC_Storelly_Options_List_Table::spbwc_count_all_statuses(),
            ) );
        }

        /**
         * AJAX — rename a pricing option (inline title edit on the list page).
         */
        public function spbwc_rename_option() {
            check_ajax_referer( 'spbwc_options_list_nonce', 'nonce' );
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Forbidden.', 'storelly-product-builder-for-woocommerce' ) ), 403 );
            }
            $id    = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
            $title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
            if ( ! $id || '' === $title ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Invalid data.', 'storelly-product-builder-for-woocommerce' ) ) );
            }
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin inline rename.
            $wpdb->update(
                $wpdb->prefix . 'storelly_product_builder_options',
                array( 'title' => $title ),
                array( 'id'    => $id ),
                array( '%s' ),
                array( '%d' )
            );
            $this->spbwc_flush_option_caches( $id );
            wp_send_json_success( array(
                'title' => $title,
                'msg'   => esc_html__( 'Renamed.', 'storelly-product-builder-for-woocommerce' ),
            ) );
        }

        /**
         * AJAX — bulk action on multiple pricing options.
         *
         * Supported bulk_action values: publish | draft | trash
         * Expects POST[ids] as comma-separated integer IDs.
         */
        public function spbwc_bulk_options() {
            check_ajax_referer( 'spbwc_options_list_nonce', 'nonce' );
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Forbidden.', 'storelly-product-builder-for-woocommerce' ) ), 403 );
            }
            $raw_ids     = isset( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '';
            $ids         = array_filter( array_map( 'absint', explode( ',', $raw_ids ) ) );
            $bulk_action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';

            if ( empty( $ids ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'No items selected.', 'storelly-product-builder-for-woocommerce' ) ) );
            }
            if ( ! in_array( $bulk_action, array( 'publish', 'draft', 'trash' ), true ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Invalid action.', 'storelly-product-builder-for-woocommerce' ) ) );
            }

            global $wpdb;
            $count        = count( $ids );
            $placeholders = implode( ',', array_fill( 0, $count, '%d' ) );

            if ( 'trash' === $bulk_action ) {
                foreach ( $ids as $id ) {
                    $this->spbwc_delete_option( $id );
                }
            } else {
                $pub = ( 'publish' === $bulk_action ) ? 1 : 0;
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->query(
                    $wpdb->prepare(
                        "UPDATE {$wpdb->prefix}storelly_product_builder_options SET published = %d WHERE id IN ($placeholders)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a list of '%d' literals. nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string, php.lang.security.injection.tainted-callable.tainted-callable
                        array_merge( array( $pub ), array_values( $ids ) )
                    )
                );
                foreach ( $ids as $id ) {
                    $this->spbwc_flush_option_caches( $id );
                }
            }

            wp_send_json_success( array(
                /* translators: %d: number of option groups updated */
                'msg'    => esc_html( sprintf( _n( '%d option updated.', '%d options updated.', $count, 'storelly-product-builder-for-woocommerce' ), $count ) ),
                'counts' => SPBWC_Storelly_Options_List_Table::spbwc_count_all_statuses(),
            ) );
        }

        /**
         * AJAX — save the option from the edit page without a full reload.
         *
         * Reuses spbwc_save_option() under the hood so server-side validation
         * and storage stays in one place. The JS posts the same form fields
         * as the legacy POST submit (title, product_ids[], options[…]),
         * plus an `option_id` (0 for new) and the standard `_wpnonce`.
         */
        public function spbwc_save_option_ajax() {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified next.
            $nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
            if ( ! wp_verify_nonce( $nonce, 'spbwc_save_option_action' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Security check failed.', 'storelly-product-builder-for-woocommerce' ) ), 403 );
            }
            // Match the legacy POST flow which requires the plugin-specific
            // capability spbwc_manage_product_builder (granted to admins by
            // class-install.php). manage_options alone is not sufficient.
            if ( ! current_user_can( 'spbwc_manage_product_builder' ) && ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Forbidden.', 'storelly-product-builder-for-woocommerce' ) ), 403 );
            }
            $id     = isset( $_POST['option_id'] ) ? absint( $_POST['option_id'] ) : 0;
            $result = $this->spbwc_save_option( $id );
            if ( ! is_array( $result ) || empty( $result['status'] ) ) {
                wp_send_json_error( array( 'msg' => esc_html__( 'Save failed.', 'storelly-product-builder-for-woocommerce' ) ) );
            }
            $new_id = isset( $result['id'] ) ? absint( $result['id'] ) : $id;
            $row    = $new_id ? $this->spbwc_get_option( $new_id ) : null;
            $thumb  = $row ? SPBWC_Storelly_PB_Util::spbwc_render_option_thumbnail( (array) $row, 88 ) : '';

            wp_send_json_success( array(
                'id'        => $new_id,
                'modified'  => $row && isset( $row['modified'] ) ? $row['modified'] : current_time( 'mysql' ),
                'published' => $row && isset( $row['published'] ) ? (int) $row['published'] : 1,
                'thumbnail' => $thumb,
                'msg'       => esc_html__( 'Option saved.', 'storelly-product-builder-for-woocommerce' ),
            ) );
        }
    }
}
$SPBWC_Storelly_PB_Admin_Options = SPBWC_Storelly_PB_Admin_Options::instance();
$SPBWC_Storelly_PB_Admin_Options->spbwc_init();
