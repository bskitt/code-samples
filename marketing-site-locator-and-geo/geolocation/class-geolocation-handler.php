<?php
/**
 * Geolocation Handler Class
 * Handles MaxMind API integration and geolocation checking
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

class Shompton_Geolocation_Handler {
    
    /**
     * Constructor
     */
    public function __construct() {
        // Hook into template_redirect for early interception
        add_action('template_redirect', array($this, 'check_geolocation_redirect'), 1);
        
        // Hook into init to handle URL parameter cookie setting
        add_action('init', array($this, 'handle_country_parameter'));
    }
    
    /**
     * Main geolocation redirect check
     * Hooked to template_redirect action
     */
    public function check_geolocation_redirect() {
        // Check if plugin is enabled
        if (!get_option('shompton_plugin_enabled', '1')) {
            return;
        }
        
        // Check if we should bypass the geolocation check
        if (Shompton_Cookie_Manager::should_bypass_check()) {
            return;
        }
        
        // Skip if already on country selector page
        if ($this->is_country_selector_page()) {
            return;
        }
        
        // Skip if on debug dashboard page
        if ($this->is_debug_dashboard_page()) {
            return;
        }
        
        // Get visitor's country
        $visitor_ip = $this->get_visitor_ip();
        $country_code = $this->get_country_from_ip($visitor_ip);
        
        // Get effective country (considering test overrides)
        $effective_country = Shompton_Cookie_Manager::get_effective_country($country_code);
        
        // Handle based on country
        if ($this->is_us_visitor($effective_country)) {
            // Set session cookie for US visitors to bypass future checks
            Shompton_Cookie_Manager::set_user_selection_cookie();
        } else {
            // Redirect international visitors to country selector
            if (!empty($effective_country)) {
                wp_redirect('/select-your-country?source=maxmind&country=' . urlencode($effective_country));
                exit;
            }
        }
    }
    
    /**
     * Get country from IP using MaxMind API
     * @param string $ip IP address
     * @return string Country code or empty string on failure
     */
    public function get_country_from_ip($ip) {
        // Priority 1: Check for test cookie (debug dashboard)
        $test_country = Shompton_Cookie_Manager::get_test_cookie();
        if ($test_country) {
            return $test_country;
        }
        
        // Priority 2: Call MaxMind API
        try {
            $username = get_option('shompton_maxmind_username', '');
            $password = get_option('shompton_maxmind_password', '');
            
            $curl = curl_init("https://geoip.maxmind.com/geoip/v2.1/country/" . $ip);
            $headers = array('Authorization: Basic ' . base64_encode($username . ':' . $password));
            
            curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_TIMEOUT, 5);
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
            
            $response = curl_exec($curl);
            $http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            
            if ($http_code === 200 && $response) {
                $data = json_decode($response, true);
                if (isset($data['country']['iso_code'])) {
                    return $data['country']['iso_code'];
                }
            }
            
        } catch (Exception $e) {
            // Silent failure - log error if WP_DEBUG is enabled
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('Shompton Geolocation: MaxMind API error - ' . $e->getMessage());
            }
        }
        
        // Silent failure returns empty string, defaults to US access
        return '';
    }
    
    /**
     * Check if visitor is from US
     * @param string $country_code Country code
     * @return bool
     */
    public function is_us_visitor($country_code) {
        return $country_code === 'US' || empty($country_code); // Empty defaults to US
    }
    
    /**
     * Get visitor's IP address
     * @return string
     */
    private function get_visitor_ip() {
        // Check for IP from various headers (for proxy/CDN support)
        $ip_headers = array(
            'HTTP_CF_CONNECTING_IP',     // Cloudflare
            'HTTP_X_FORWARDED_FOR',      // Load balancer/proxy
            'HTTP_X_FORWARDED',          // Proxy
            'HTTP_X_CLUSTER_CLIENT_IP',  // Cluster
            'HTTP_FORWARDED_FOR',        // Proxy
            'HTTP_FORWARDED',            // Proxy
            'REMOTE_ADDR'                // Standard
        );
        
        foreach ($ip_headers as $header) {
            if (!empty($_SERVER[$header])) {
                $ip = $_SERVER[$header];
                // Handle comma-separated IPs (take first one)
                if (strpos($ip, ',') !== false) {
                    $ip = trim(explode(',', $ip)[0]);
                }
                // Validate IP
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return $ip;
                }
            }
        }
        
        // Fallback to REMOTE_ADDR even if private (for local testing)
        return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    }
    
    /**
     * Check if current page is the country selector page
     * @return bool
     */
    private function is_country_selector_page() {
        $request_uri = trim($_SERVER['REQUEST_URI'], '/');
        return $request_uri === 'select-your-country' || strpos($request_uri, 'select-your-country') === 0;
    }
    
    /**
     * Check if current page is the debug dashboard page
     * @return bool
     */
    private function is_debug_dashboard_page() {
        $request_uri = trim($_SERVER['REQUEST_URI'], '/');
        return $request_uri === 'test-geolocation.php' || strpos($request_uri, 'test-geolocation.php') === 0;
    }
    
    /**
     * Get country name from country code
     * @param string $country_code
     * @return string
     */
    public function get_country_name($country_code) {
        $countries = array(
            'US' => 'United States',
            'CA' => 'Canada',
            'GB' => 'United Kingdom',
            'UK' => 'United Kingdom',
            'FR' => 'France',
            'DE' => 'Germany',
            'AU' => 'Australia',
            'JP' => 'Japan',
            'CN' => 'China',
            'IN' => 'India',
            'BR' => 'Brazil',
            'MX' => 'Mexico',
            'IT' => 'Italy',
            'ES' => 'Spain',
            'NL' => 'Netherlands',
            'SE' => 'Sweden',
            'NO' => 'Norway',
            'DK' => 'Denmark',
            'FI' => 'Finland',
            'CH' => 'Switzerland',
            'AT' => 'Austria',
            'BE' => 'Belgium',
            'IE' => 'Ireland',
            'PT' => 'Portugal',
            'GR' => 'Greece',
            'PL' => 'Poland',
            'CZ' => 'Czech Republic',
            'HU' => 'Hungary',
            'RO' => 'Romania',
            'BG' => 'Bulgaria',
            'HR' => 'Croatia',
            'SI' => 'Slovenia',
            'SK' => 'Slovakia',
            'LT' => 'Lithuania',
            'LV' => 'Latvia',
            'EE' => 'Estonia'
        );
        
        return isset($countries[$country_code]) ? $countries[$country_code] : $country_code;
    }
    
    /**
     * Handle country parameter from URL
     * This allows setting cookies via URL parameters like ?country=US
     */
    public function handle_country_parameter() {
        // Check if country parameter is present
        if (!isset($_GET['country'])) {
            return;
        }
        
        $country = sanitize_text_field($_GET['country']);
        
        // Validate country parameter
        if (empty($country) || strlen($country) !== 2) {
            return;
        }
        
        // Convert to uppercase
        $country = strtoupper($country);
        
        // Handle based on country selection
        if ($country === 'US') {
            // Set user selection cookie for US
            Shompton_Cookie_Manager::set_user_selection_cookie();
            
            // Optional: Remove the parameter from URL and redirect to clean URL
            $clean_url = remove_query_arg('country');
            if ($clean_url !== $_SERVER['REQUEST_URI']) {
                wp_redirect($clean_url);
                exit;
            }
        } else {
            // For international countries, we don't set a cookie
            // The admin can handle the redirect to international site in their page
            // But we can still clean the URL if desired
            $clean_url = remove_query_arg('country');
            if ($clean_url !== $_SERVER['REQUEST_URI']) {
                wp_redirect($clean_url);
                exit;
            }
        }
    }
    
    /**
     * Test MaxMind API connection
     * @return array Result with success status and message
     */
    public function test_api_connection() {
        $test_ip = '8.8.8.8'; // Google DNS IP for testing
        $country_code = $this->get_country_from_ip($test_ip);
        
        if (!empty($country_code)) {
            return array(
                'success' => true,
                'message' => 'API connection successful. Test IP returned: ' . $country_code
            );
        } else {
            return array(
                'success' => false,
                'message' => 'API connection failed. Please check your credentials.'
            );
        }
    }
}
