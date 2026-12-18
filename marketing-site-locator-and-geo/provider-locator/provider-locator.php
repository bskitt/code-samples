<?php
/**
 * Provider Locator
 * Self-contained provider locator component for shompton-static sites
 * 
 * Usage: <?php include 'inc/provider-locator/provider-locator.php'; ?>
 * 
 * @version 1.0
 * @author Shompton
 */

// Load configuration
$pl_config_path = __DIR__ . '/config.json';
$pl_config = json_decode(file_get_contents($pl_config_path), true);

// Extract settings
$pl_brand = $pl_config['brand'] ?? 'ExampleBrand';
$pl_cc = $pl_config['cc'] ?? 'CA';
$pl_unit = $pl_config['unit'] ?? 'km';
$pl_default_radius = $pl_config['default_radius'] ?? '40';
$pl_google_maps_key = $pl_config['google_maps_key'] ?? '';

// Derive country name from cc
$pl_country = ($pl_cc === 'CA') ? 'Canada' : 'United States';

// Set radius options based on unit
if ($pl_unit === 'km') {
    $pl_radius_options = ['40', '80', '160'];
} else {
    $pl_radius_options = ['25', '50', '100'];
}

// Get the base path for assets (relative to the page including this file)
$pl_base_path = 'inc/provider-locator';
?>

<!-- Provider Locator Styles -->
<link rel="stylesheet" href="<?php echo $pl_base_path; ?>/provider-locator.css">

<!-- Provider Locator HTML -->
<div id="wp-custom-map" style="opacity: 0;">
    <div id="custom-map-search">    
        <div class="custom-map-wrapper">
            <form id="wgm-location-search">
                <input name="wgm-location" type="text" id="wgm-location" placeholder="Enter Your Address">
                <input name="cc" type="hidden" value="<?php echo htmlspecialchars($pl_cc); ?>">
                <input name="brand" type="hidden" value="<?php echo htmlspecialchars($pl_brand); ?>">
                <input name="unit" type="hidden" value="<?php echo htmlspecialchars($pl_unit); ?>">
                <input name="country" type="hidden" value="<?php echo htmlspecialchars($pl_country); ?>">
                
                <span class="radius-container">
                    <label for="radius" id="radius-label">Radius: <span id="radius-value"><?php echo htmlspecialchars($pl_default_radius); ?></span></label>
                    <select id="radius" name="radius">
                        <?php foreach ($pl_radius_options as $option): ?>
                            <option value="<?php echo htmlspecialchars($option); ?>" <?php echo ($option === $pl_default_radius) ? 'selected' : ''; ?>><?php echo htmlspecialchars($option); ?></option>
                        <?php endforeach; ?>
                    </select>
                </span>
                
                <button id="wgm-submit" type="submit" class="form-submit-button" data-component="button">Search</button>
            </form>
            <button id="wgm-my-location" type="button" class="form-submit-button" data-component="button">
                Use Current Location
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="3"/><line x1="12" y1="2" x2="12" y2="4"/><line x1="12" y1="20" x2="12" y2="22"/><line x1="2" y1="12" x2="4" y2="12"/><line x1="20" y1="12" x2="22" y2="12"/></svg>
            </button>
        </div>
    </div>

    <div id="custom-map-container"></div>
    <div id="markers" style="display: none;"></div>
    <div class="custom-map-loading">
        <div class="loading-spinner"></div>
    </div>
    <div class="clear"></div>
    <input type="hidden" value="0" id="boundsnumber" name="boundsnumber" />
</div>

<!-- Provider Locator Scripts -->
<script>
    // Pass config to JavaScript
    var pl_config = {
        country: '<?php echo $pl_cc; ?>',
        brand: '<?php echo $pl_brand; ?>',
        unit: '<?php echo $pl_unit; ?>',
        country_name: '<?php echo $pl_country; ?>',
        ajax_url: '<?php echo $pl_base_path; ?>/ajax.php'
    };
</script>
<script src="https://maps.googleapis.com/maps/api/js?key=<?php echo htmlspecialchars($pl_google_maps_key); ?>&loading=async&libraries=marker,geometry,places&callback=pl_initialize" async defer></script>
<script src="<?php echo $pl_base_path; ?>/provider-locator.js"></script>
