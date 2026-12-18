<?php
/**
 * Country Selector Class
 * Handles virtual country selector page and form processing
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

class Shompton_Country_Selector {
    
    /**
     * Constructor
     */
    public function __construct() {
        // Hook into template_redirect to intercept country selector URL
        add_action('template_redirect', array($this, 'intercept_country_selector_url'));
        
        // Handle form submissions
        add_action('init', array($this, 'process_country_selection'));
    }
    
    /**
     * Intercept /select-your-country URL and display selector page
     */
    public function intercept_country_selector_url() {
        $request_uri = trim($_SERVER['REQUEST_URI'], '/');
        
        // Check if this is the country selector page
        if ($request_uri === 'select-your-country' || strpos($request_uri, 'select-your-country') === 0) {
            $this->display_country_selector();
            exit;
        }
    }
    
    /**
     * Display the country selector page
     */
    public function display_country_selector() {
        // Get current theme's header
        get_header();
        
        // Get configuration
        $config = $this->get_selector_configuration();
        
        // Get detected country from URL parameter
        $detected_country = isset($_GET['country']) ? sanitize_text_field($_GET['country']) : '';
        $source = isset($_GET['source']) ? sanitize_text_field($_GET['source']) : '';
        
        // Load the country selector template
        include SHOMPTON_GEO_PLUGIN_DIR . 'templates/country-selector.php';
        
        // Get current theme's footer
        get_footer();
    }
    
    /**
     * Process country selection form submission
     */
    public function process_country_selection() {
        // Check if this is a country selection form submission
        if (!isset($_POST['shompton_country_selection']) || !isset($_POST['selected_country'])) {
            return;
        }
        
        // Verify nonce for security
        if (!wp_verify_nonce($_POST['shompton_country_nonce'], 'shompton_country_selection')) {
            wp_die('Security check failed');
        }
        
        $selected_country = sanitize_text_field($_POST['selected_country']);
        
        // Handle based on selection
        if ($selected_country === 'US') {
            // US selection: Set cookie and redirect to US site
            Shompton_Cookie_Manager::set_user_selection_cookie();
            $redirect_url = get_option('shompton_button1_url', 'https://example-brand.com');
            wp_redirect($redirect_url);
            exit;
        } else {
            // International selection: Redirect to international site (no cookie needed)
            $redirect_url = get_option('shompton_button2_url', 'https://example-brand.ca');
            wp_redirect($redirect_url);
            exit;
        }
    }
    
    /**
     * Get selector configuration from admin settings
     * @return array
     */
    public function get_selector_configuration() {
        return array(
            'page_heading' => get_option('shompton_page_heading', 'Select your country or region to learn more about Example Brand'),
            'button1_text' => get_option('shompton_button1_text', 'United States'),
            'button2_text' => get_option('shompton_button2_text', 'Canada'),
            'button1_url' => get_option('shompton_button1_url', 'https://example-brand.com'),
            'button2_url' => get_option('shompton_button2_url', 'https://example-brand.ca')
        );
    }
    
    /**
     * Get country name from country code for display
     * @param string $country_code
     * @return string
     */
    public function get_country_display_name($country_code) {
        $handler = new Shompton_Geolocation_Handler();
        return $handler->get_country_name($country_code);
    }
    
    /**
     * Generate country selector form HTML
     * @param array $config Configuration array
     * @param string $detected_country Detected country code
     * @return string HTML form
     */
    public function generate_selector_form($config, $detected_country = '') {
        $nonce = wp_nonce_field('shompton_country_selection', 'shompton_country_nonce', true, false);
        
        $detected_text = '';
        if (!empty($detected_country)) {
            $country_name = $this->get_country_display_name($detected_country);
            $detected_text = '<p class="detected-country">We detected you are visiting from: <strong>' . esc_html($country_name) . '</strong></p>';
        }
        
        $form_html = '
        <div class="shompton-country-selector">
            <div class="country-selector-content">
                <h1>' . esc_html($config['page_heading']) . '</h1>
                ' . $detected_text . '
                <form method="post" class="country-selection-form">
                    ' . $nonce . '
                    <input type="hidden" name="shompton_country_selection" value="1">
                    
                    <div class="country-buttons">
                        <button type="submit" name="selected_country" value="US" class="country-button us-button">
                            ' . esc_html($config['button1_text']) . '
                        </button>
                        
                        <button type="submit" name="selected_country" value="INTL" class="country-button intl-button">
                            ' . esc_html($config['button2_text']) . '
                        </button>
                    </div>
                </form>
            </div>
        </div>';
        
        return $form_html;
    }
    
    /**
     * Enqueue country selector styles and scripts
     */
    public function enqueue_assets() {
        // Enqueue CSS
        wp_enqueue_style(
            'shompton-country-selector',
            SHOMPTON_GEO_PLUGIN_URL . 'assets/css/country-selector.css',
            array(),
            SHOMPTON_GEO_VERSION
        );
        
        // Enqueue JavaScript
        wp_enqueue_script(
            'shompton-country-selector',
            SHOMPTON_GEO_PLUGIN_URL . 'assets/js/country-selector.js',
            array('jquery'),
            SHOMPTON_GEO_VERSION,
            true
        );
    }
}
