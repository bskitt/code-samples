/**
 * Provider Locator - JavaScript
 * Combined Google Maps + Autocomplete functionality
 * 
 * Reads theme colors from CSS variables for seamless integration
 * 
 * @version 1.0
 * @author Shompton
 */

// Global variables
var geocoder;
var coded_location = null;
var map = null;
var nav_intent = null;
var map_center = { lat: 43.651070, lng: -79.347015 }; // Default: Toronto
var activeInfoWindow;

/**
 * Get primary color from CSS variable (inherits from host site theme)
 * Falls back through multiple variable names for compatibility
 */
function getPrimaryColor() {
    var root = document.documentElement;
    var computed = getComputedStyle(root);
    
    // Try various common CSS variable names
    var color = computed.getPropertyValue('--color-primary').trim() ||
                computed.getPropertyValue('--color-coral').trim() ||
                computed.getPropertyValue('--primary-color').trim() ||
                computed.getPropertyValue('--accent-color').trim() ||
                '#ffa28b'; // Ultimate fallback
    
    return color;
}

/**
 * Initialize Google Maps Autocomplete
 * Called by Google Maps API callback
 */
function pl_initialize() {
    var input = document.getElementById("wgm-location");
    var options = {
        componentRestrictions: { country: pl_config.country }
    };
    var autocomplete = new google.maps.places.Autocomplete(input, options);

    google.maps.event.addListener(autocomplete, "place_changed", function () {
        var place = autocomplete.getPlace();

        if ('geometry' in place) {
            coded_location = {
                'lat': place.geometry.location.lat(),
                'lng': place.geometry.location.lng()
            };
            map_navigate(coded_location);
        }
    });

    geocoder = new google.maps.Geocoder();
    
    // Trigger initial setup after Maps API is ready
    initProviderLocator();
}

/**
 * Process successful geolocation
 */
function navigator_process_location(position) {
    map_navigate({
        'lat': position.coords.latitude,
        'lng': position.coords.longitude
    });
}

/**
 * Handle geolocation errors
 */
function navigator_errorHandler(err) {
    var container = document.querySelector(".custom-map-loading");
    if (container) container.style.display = 'none';
    
    var mapContainer = document.getElementById('custom-map-container');
    if (mapContainer) {
        mapContainer.innerHTML = '<h3 class="pl-message">Please enter an address above to begin your search.</h3>';
    }
}

/**
 * Initialize map with grayscale style
 */
function map_init() {
    var grayStyles = [
        {
            featureType: "all",
            stylers: [
                { saturation: -90 },
                { lightness: 50 }
            ]
        }
    ];

    var args = {
        zoom: 9,
        center: map_center,
        styles: grayStyles,
        mapTypeId: google.maps.MapTypeId.ROADMAP,
        mapId: "PROVIDER_LOCATOR_MAP"
    };

    // Create map container HTML
    var container = document.getElementById('custom-map-container');
    container.innerHTML = '<div id="custom-map"></div><div id="custom-map-search-results-wrp"></div>';
    
    // Hide loading indicator
    var loading = document.querySelector(".custom-map-loading");
    if (loading) loading.style.display = 'none';

    // Initialize map
    map = new google.maps.Map(document.getElementById("custom-map"), args);
    map.markers = [];

    // Listen for map bounds changes
    map.addListener('bounds_changed', (function () {
        var timer;
        return function () {
            clearTimeout(timer);
            timer = setTimeout(map_move, 500);
        }
    })());
}

/**
 * Navigate map to position
 */
function map_navigate(pos) {
    if (!document.getElementById("custom-map")) {
        map_center.lat = pos.lat;
        map_center.lng = pos.lng;

        nav_intent = {
            'lat': pos.lat,
            'lng': pos.lng
        };

        map_init();
    } else {
        var radiusSelect = document.getElementById('radius');
        var meter_size = 1000 * parseInt(radiusSelect.value);

        map.setCenter(pos);

        var bounds = map.getBounds();
        var poit_nord = { 'lng': pos.lng, 'lat': bounds.getNorthEast().lat() };
        var poit_east = { 'lng': bounds.getNorthEast().lng(), 'lat': pos.lat };

        var dist_nord = google.maps.geometry.spherical.computeDistanceBetween(pos, poit_nord);
        var dist_east = google.maps.geometry.spherical.computeDistanceBetween(pos, poit_east);

        var deg_meridian = dist_nord / (poit_nord.lat - pos.lat);
        var deg_parallel = dist_east / (poit_east.lng - pos.lng);

        var new_bounds = new google.maps.LatLngBounds();
        new_bounds.extend({
            'lng': pos.lng - meter_size / deg_parallel,
            'lat': pos.lat - meter_size / deg_meridian
        });
        new_bounds.extend({
            'lng': pos.lng + meter_size / deg_parallel,
            'lat': pos.lat + meter_size / deg_meridian
        });

        map.fitBounds(new_bounds);
    }
}

/**
 * Handle map movement
 */
function map_move() {
    if (nav_intent == null) {
        map_query();
    } else {
        map_navigate(nav_intent);
        nav_intent = null;
    }
}

/**
 * Query providers via AJAX
 */
function map_query() {
    var newCenter = map.getCenter();
    var newLat = newCenter.lat();
    var newLng = newCenter.lng();

    if (coded_location != null) {
        if (Math.abs(newLat - coded_location.lat) > 0.02 || Math.abs(newLng - coded_location.lng) > 0.02) {
            document.getElementById('wgm-location').value = '';
        }
    }

    var bounds = map.getBounds();
    var ne = bounds.getNorthEast();
    var sw = bounds.getSouthWest();

    var radius_meters = google.maps.geometry.spherical.computeDistanceBetween(newCenter, ne);
    var radius_desired = document.getElementById('radius').value;
    var cc = document.querySelector('input[name=cc]').value;
    var brand = document.querySelector('input[name=brand]').value;
    var unit = document.querySelector('input[name=unit]').value;
    var country = document.querySelector('input[name=country]').value;

    var formatted = document.getElementById('wgm-location').value;
    if (formatted === '') {
        formatted = 'your location';
    }

    // Build form data
    var fd = new FormData();
    fd.append('lat', newLat);
    fd.append('lng', newLng);
    fd.append('lat_lc', sw.lat());
    fd.append('lat_uc', ne.lat());
    fd.append('lng_lc', sw.lng());
    fd.append('lng_uc', ne.lng());
    fd.append('radius_desired', radius_desired);
    fd.append('radius_meters', radius_meters);
    fd.append('formatted', formatted);
    fd.append('cc', cc);
    fd.append('brand', brand);
    fd.append('unit', unit);
    fd.append('country', country);

    // AJAX request
    fetch(pl_config.ajax_url, {
        method: 'POST',
        body: fd
    })
    .then(response => response.json())
    .then(data => map_update(data))
    .catch(error => {
        console.error('Provider Locator Error:', error);
        show_search_results('<div id="custom-map-search-results"><h3 class="noresultemsg">Error loading providers. Please try again.</h3></div>');
    });
}

/**
 * Update map with provider results
 */
function map_update(data) {
    if (!document.getElementById("custom-map")) {
        map_init();
    }

    show_search_results(data.search_items_html);

    // Update markers container
    document.getElementById('markers').innerHTML = data.markers_html;

    // Clear existing markers
    for (var i = 0; i < map.markers.length; i++) {
        map.markers[i].setMap(null);
    }
    map.markers = [];

    // Add "You" marker for user location
    var primaryColor = getPrimaryColor();
    
    var userMarkerContent = document.createElement('div');
    userMarkerContent.style.position = 'relative';
    userMarkerContent.style.display = 'flex';
    userMarkerContent.style.flexDirection = 'column';
    userMarkerContent.style.alignItems = 'center';

    var userPinHead = document.createElement('div');
    userPinHead.style.backgroundColor = '#ffffff';
    userPinHead.style.color = '#000000';
    userPinHead.style.borderRadius = '50%';
    userPinHead.style.width = '30px';
    userPinHead.style.height = '30px';
    userPinHead.style.display = 'flex';
    userPinHead.style.alignItems = 'center';
    userPinHead.style.justifyContent = 'center';
    userPinHead.style.border = '2px solid #ffffff';
    userPinHead.style.fontSize = '10px';
    userPinHead.style.fontWeight = 'bold';
    userPinHead.textContent = 'You';

    var userPinTail = document.createElement('div');
    userPinTail.style.width = '0px';
    userPinTail.style.height = '0px';
    userPinTail.style.marginTop = '-4px';
    userPinTail.style.borderLeft = '10px solid transparent';
    userPinTail.style.borderRight = '10px solid transparent';
    userPinTail.style.borderTop = '15px solid #ffffff';

    userMarkerContent.appendChild(userPinHead);
    userMarkerContent.appendChild(userPinTail);

    var userMarker = new google.maps.marker.AdvancedMarkerElement({
        position: map.getCenter(),
        map: map,
        content: userMarkerContent
    });

    map.markers.push(userMarker);

    // Add provider markers
    var markerElements = document.querySelectorAll('#markers .marker');
    markerElements.forEach(function(markerEl) {
        add_marker(markerEl, map);
    });
}

/**
 * Show search results in sidebar
 */
function show_search_results(result_html) {
    var wrapper = document.getElementById('custom-map-search-results-wrp');
    if (wrapper) {
        wrapper.innerHTML = result_html;
    }
}

/**
 * Add a provider marker to the map
 */
function add_marker(markerEl, map) {
    var lat = parseFloat(markerEl.getAttribute('data-lat'));
    var lng = parseFloat(markerEl.getAttribute('data-lng'));
    var number = markerEl.getAttribute('data-number');
    var latlng = new google.maps.LatLng(lat, lng);

    // Get theme color for markers
    var primaryColor = getPrimaryColor();

    // Create custom marker content
    var markerContent = document.createElement('div');
    markerContent.style.position = 'relative';
    markerContent.style.display = 'flex';
    markerContent.style.flexDirection = 'column';
    markerContent.style.alignItems = 'center';

    var pinHead = document.createElement('div');
    pinHead.style.backgroundColor = primaryColor;
    pinHead.style.color = '#FFFFFF';
    pinHead.style.borderRadius = '50%';
    pinHead.style.width = '24px';
    pinHead.style.height = '24px';
    pinHead.style.display = 'flex';
    pinHead.style.alignItems = 'center';
    pinHead.style.justifyContent = 'center';
    pinHead.style.border = '2px solid ' + primaryColor;
    pinHead.style.fontSize = '12px';
    pinHead.style.fontWeight = 'bold';
    pinHead.textContent = number;

    var pinTail = document.createElement('div');
    pinTail.style.width = '0px';
    pinTail.style.height = '0px';
    pinTail.style.marginTop = '-2px';
    pinTail.style.borderLeft = '6px solid transparent';
    pinTail.style.borderRight = '6px solid transparent';
    pinTail.style.borderTop = '10px solid ' + primaryColor;

    markerContent.appendChild(pinHead);
    markerContent.appendChild(pinTail);

    // Create advanced marker
    var marker = new google.maps.marker.AdvancedMarkerElement({
        position: latlng,
        map: map,
        content: markerContent
    });

    map.markers.push(marker);

    // Create info window with marker HTML content
    var infoContent = markerEl.innerHTML;
    if (infoContent) {
        var infowindow = new google.maps.InfoWindow({
            content: infoContent
        });

        google.maps.event.addListener(marker, 'click', function () {
            if (activeInfoWindow) {
                activeInfoWindow.close();
            }
            infowindow.open(map, marker);
            activeInfoWindow = infowindow;
        });
    }
}

/**
 * Initialize provider locator functionality
 */
function initProviderLocator() {
    // Fade in the component
    setTimeout(function() {
        var wrapper = document.getElementById('wp-custom-map');
        if (wrapper) {
            wrapper.style.transition = 'opacity 0.5s ease';
            wrapper.style.opacity = '1';
        }
    }, 500);

    // Try to get user's location on page load
    if (document.getElementById("wp-custom-map") && navigator.geolocation) {
        var options = { timeout: 15000 };
        navigator.geolocation.getCurrentPosition(navigator_process_location, navigator_errorHandler, options);
    } else {
        navigator_errorHandler();
    }

    // Form submission handler
    var form = document.getElementById("wgm-location-search");
    if (form) {
        form.addEventListener('submit', function(e) {
            e.preventDefault();

            var address = document.getElementById('wgm-location').value;

            geocoder.geocode({ 'address': address }, function(results, status) {
                if (status === 'OK') {
                    document.getElementById('wgm-location').value = results[0].formatted_address;
                    coded_location = {
                        'lat': results[0].geometry.location.lat(),
                        'lng': results[0].geometry.location.lng()
                    };
                    map_navigate(coded_location);
                } else {
                    navigator_errorHandler(status);
                }
            });
        });
    }

    // "Use Current Location" button handler
    var myLocationBtn = document.getElementById("wgm-my-location");
    if (myLocationBtn) {
        myLocationBtn.addEventListener('click', function(e) {
            e.preventDefault();
            
            var container = document.getElementById('custom-map-container');
            if (container) container.innerHTML = '';
            
            var loading = document.querySelector(".custom-map-loading");
            if (loading) loading.style.display = 'flex';

            if (navigator.geolocation) {
                var options = { timeout: 15000 };
                navigator.geolocation.getCurrentPosition(navigator_process_location, navigator_errorHandler, options);
            } else {
                navigator_errorHandler();
            }
        });
    }

    // Radius change handler
    var radiusSelect = document.getElementById("radius");
    if (radiusSelect) {
        radiusSelect.addEventListener('change', function() {
            // Update displayed radius value
            var radiusValue = document.getElementById('radius-value');
            if (radiusValue) {
                radiusValue.textContent = this.value;
            }

            // Re-query with new radius if map exists
            if (map != null) {
                var center = map.getCenter();
                map_navigate({ 'lat': center.lat(), 'lng': center.lng() });
            }
        });
    }
}
