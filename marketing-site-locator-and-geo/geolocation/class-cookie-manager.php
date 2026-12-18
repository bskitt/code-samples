<?php
/**
 * Cookie Manager Class
 * Handles simplified 2-cookie system for user preferences and testing
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

class Shompton_Cookie_Manager {
    
    /**
     * Cookie names
     */
    const USER_SELECTION_COOKIE = 'user_selected_country';
    const TEST_COOKIE = 'test_country';
    
    /**
     * Set user selection cookie (session-only)
     * This bypasses all future geolocation checks
     */
    public static function set_user_selection_cookie() {
        setcookie(self::USER_SELECTION_COOKIE, 'true', 0, '/');
    }
    
    /**
     * Check if user has made a previous selection
     * @return bool
     */
    public static function has_user_selection() {
        return isset($_COOKIE[self::USER_SELECTION_COOKIE]) && $_COOKIE[self::USER_SELECTION_COOKIE] === 'true';
    }
    
    /**
     * Set test cookie for debug dashboard (1-hour expiration)
     * @param string $country_code Country code to test with
     */
    public static function set_test_cookie($country_code) {
        setcookie(self::TEST_COOKIE, $country_code, time() + 3600, '/');
    }
    
    /**
     * Get test cookie value
     * @return string|null
     */
    public static function get_test_cookie() {
        return isset($_COOKIE[self::TEST_COOKIE]) ? $_COOKIE[self::TEST_COOKIE] : null;
    }
    
    /**
     * Clear test cookies
     */
    public static function clear_test_cookies() {
        setcookie(self::TEST_COOKIE, '', time() - 3600, '/');
    }
    
    /**
     * Clear all plugin cookies
     */
    public static function clear_all_cookies() {
        setcookie(self::USER_SELECTION_COOKIE, '', time() - 3600, '/');
        setcookie(self::TEST_COOKIE, '', time() - 3600, '/');
    }
    
    /**
     * Get effective country considering test overrides
     * Priority: test cookie > actual geolocation
     * @param string $actual_country Actual detected country
     * @return string
     */
    public static function get_effective_country($actual_country) {
        $test_country = self::get_test_cookie();
        return $test_country ? $test_country : $actual_country;
    }
    
    /**
     * Should bypass geolocation check?
     * @return bool
     */
    public static function should_bypass_check() {
        // Skip if user has already made a selection
        if (self::has_user_selection()) {
            return true;
        }
        
        // Skip if admin area
        if (is_admin()) {
            return true;
        }
        
        // Skip if AJAX request
        if (wp_doing_ajax()) {
            return true;
        }
        
        // Skip if REST API request
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return true;
        }
        
        return false;
    }
    
    /**
     * Get all cookie values for debugging
     * @return array
     */
    public static function get_all_cookie_values() {
        return array(
            'user_selected_country' => isset($_COOKIE[self::USER_SELECTION_COOKIE]) ? $_COOKIE[self::USER_SELECTION_COOKIE] : 'Not set',
            'test_country' => isset($_COOKIE[self::TEST_COOKIE]) ? $_COOKIE[self::TEST_COOKIE] : 'Not set'
        );
    }
}
