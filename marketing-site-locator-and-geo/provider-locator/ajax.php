<?php
/**
 * Provider Locator - AJAX Endpoint
 * Handles Salesforce API communication for provider search
 * 
 * @version 1.0
 * @author Shompton
 */

// Set JSON content type
header('Content-Type: application/json');

// Load configuration
$config_path = __DIR__ . '/config.json';
$config = json_decode(file_get_contents($config_path), true);

// Get Salesforce credentials from config
$sf_client_id = $config['salesforce']['client_id'] ?? '';
$sf_client_secret = $config['salesforce']['client_secret'] ?? '';
$sf_token_url = $config['salesforce']['token_url'] ?? '';

/**
 * Get Salesforce OAuth token
 */
function getSalesForceToken($client_id, $client_secret, $token_url) {
    $grant_type = "client_credentials";

    $curl = curl_init();

    curl_setopt_array($curl, [
        CURLOPT_URL => $token_url,
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            "Content-Type: application/x-www-form-urlencoded"
        ],
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => $grant_type,
            'client_id' => $client_id,
            'client_secret' => $client_secret
        ])
    ]);

    $response = curl_exec($curl);
    $error = curl_error($curl);
    curl_close($curl);

    if ($error) {
        return false;
    }

    $response = json_decode($response, true);
    return $response['access_token'] ?? false;
}

/**
 * Query Salesforce for providers
 */
function getProvidersFromSalesforce($token, $lat, $lng, $radius, $unit, $brand, $country) {
    $url = "https://example.my.salesforce.com/services/apexrest/ProviderLocator?" . http_build_query([
        'lat' => $lat,
        'long' => $lng,
        'radius' => $radius,
        'unit' => $unit,
        'brand' => $brand,
        'country' => $country
    ]);

    $headers = [
        "Content-Type: application/json",
        "Authorization: Bearer $token"
    ];

    $curl = curl_init();

    curl_setopt_array($curl, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers
    ]);

    $response = curl_exec($curl);
    $error = curl_error($curl);
    curl_close($curl);

    if ($error) {
        return false;
    }

    return $response;
}

/**
 * Normalize Salesforce result to standard format
 */
function normalizeResult($result) {
    $normalized = new stdClass();
    
    $normalized->name = $result->Display_Name__c ?? '';
    
    // Build address from ShippingAddress
    if (isset($result->ShippingAddress)) {
        $addr = $result->ShippingAddress;
        $normalized->address = implode(', ', array_filter([
            $addr->street ?? '',
            $addr->city ?? '',
            ($addr->stateCode ?? '') . ' ' . ($addr->postalCode ?? '')
        ]));
        $normalized->lat = $addr->latitude ?? 0;
        $normalized->lng = $addr->longitude ?? 0;
    } else {
        $normalized->address = '';
        $normalized->lat = 0;
        $normalized->lng = 0;
    }
    
    $normalized->website = $result->Display_Website__c ?? '';
    $normalized->phone = $result->Display_Phone_Number__c ?? '';
    
    return $normalized;
}

/**
 * Build HTML for a single provider (list sidebar)
 */
function buildListItemHtml($result, $index) {
    $html = '<div class="map-right item listside"><div class="map-right-padding">';
    $html .= '<div class="location-number"><span>' . $index . '</span></div>';
    $html .= '<div class="location-data">';
    $html .= '<h3>' . htmlspecialchars($result->name) . '</h3>';
    $html .= '<p>' . htmlspecialchars($result->address);
    
    // Website link
    if (!empty($result->website)) {
        $website = $result->website;
        if (strpos($website, 'http') === false) {
            $website = 'https://' . $website;
        }
        $html .= '<br/><a target="_blank" href="' . htmlspecialchars($website) . '">Visit Website</a>';
    }
    
    // Phone
    if (!empty($result->phone)) {
        $html .= '<br/>' . htmlspecialchars($result->phone);
    }
    
    $html .= '</p></div></div></div>';
    
    return $html;
}

/**
 * Build HTML for map marker popup
 */
function buildMarkerHtml($result, $index) {
    $html = '<div class="marker" data-number="' . $index . '" data-lat="' . $result->lat . '" data-lng="' . $result->lng . '">';
    $html .= '<div class="map-right mapside">';
    $html .= '<h3>' . htmlspecialchars($result->name) . '</h3>';
    $html .= '<p>' . htmlspecialchars($result->address);
    
    // Website link
    if (!empty($result->website)) {
        $website = $result->website;
        if (strpos($website, 'http') === false) {
            $website = 'https://' . $website;
        }
        $html .= '<br/><a target="_blank" href="' . htmlspecialchars($website) . '">Visit Website</a>';
    }
    
    // Phone
    if (!empty($result->phone)) {
        $html .= '<br/>' . htmlspecialchars($result->phone);
    }
    
    $html .= '</p></div></div>';
    
    return $html;
}

/**
 * Build "no results" error message
 */
function buildNoResultsMessage($formatted, $radius, $unit) {
    $unit_label = ($unit === 'km') ? 'kilometers' : 'miles';
    return 'There are no providers within ' . $radius . ' ' . $unit_label . ' of ' . htmlspecialchars($formatted);
}

// ============================================
// Main Request Handler
// ============================================

// Get POST data
$lat = floatval($_POST['lat'] ?? 0);
$lng = floatval($_POST['lng'] ?? 0);
$radius = intval($_POST['radius_desired'] ?? 40);
$unit = $_POST['unit'] ?? 'km';
$brand = $_POST['brand'] ?? 'ExampleBrand';
$country = $_POST['country'] ?? 'Canada';
$formatted = $_POST['formatted'] ?? 'your location';

// Validate required params
if ($lat === 0.0 && $lng === 0.0) {
    echo json_encode([
        'markers_html' => '',
        'search_items_html' => '<div id="custom-map-search-results"><h3 class="noresultemsg">Please enter an address or allow location access to search.</h3></div>'
    ]);
    exit;
}

// Get Salesforce token
$token = getSalesForceToken($sf_client_id, $sf_client_secret, $sf_token_url);

if (!$token) {
    echo json_encode([
        'markers_html' => '',
        'search_items_html' => '<div id="custom-map-search-results"><h3 class="noresultemsg">Unable to connect to provider database. Please try again later.</h3></div>'
    ]);
    exit;
}

// Query Salesforce
$json_response = getProvidersFromSalesforce($token, $lat, $lng, $radius, $unit, $brand, $country);

if (!$json_response) {
    echo json_encode([
        'markers_html' => '',
        'search_items_html' => '<div id="custom-map-search-results"><h3 class="noresultemsg">Unable to search providers. Please try again later.</h3></div>'
    ]);
    exit;
}

// Parse results (Salesforce returns double-encoded JSON)
$results = json_decode(json_decode($json_response));

// Check if we have results
if (empty($results) || isset($results->errors)) {
    echo json_encode([
        'markers_html' => '',
        'search_items_html' => '<div id="custom-map-search-results"><h3 class="noresultemsg">' . buildNoResultsMessage($formatted, $radius, $unit) . '</h3></div>'
    ]);
    exit;
}

// Build HTML for results
$markers_html = '';
$search_items_html = '';
$index = 1;

foreach ($results as $result) {
    $normalized = normalizeResult($result);
    $search_items_html .= buildListItemHtml($normalized, $index);
    $markers_html .= buildMarkerHtml($normalized, $index);
    $index++;
}

// Return response
echo json_encode([
    'markers_html' => $markers_html,
    'search_items_html' => '<div id="custom-map-search-results">' . $search_items_html . '</div>'
]);
