<?php
/*
 * @Author 		engr.sumonazma@gmail.com
 * Copyright: 	mage-people.com
*/
if (!defined("ABSPATH")) {
    die();
} // Cannot access pages directly

$label = MPTBM_Function::get_name();
$days = MP_Global_Function::week_day();
$days_name = array_keys($days);
$schedule = [];



if (!function_exists('pointInPolygon')) {
    function pointInPolygon($point, $polygon) {
        $x = isset($point['latitude']) ? floatval($point['latitude']) : (isset($point['lat']) ? floatval($point['lat']) : (isset($point[0]) ? floatval($point[0]) : 0));
        $y = isset($point['longitude']) ? floatval($point['longitude']) : (isset($point['lng']) ? floatval($point['lng']) : (isset($point[1]) ? floatval($point[1]) : 0));
        $inside = false;
        $n = count($polygon);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            $xi = floatval($polygon[$i]['latitude']);
            $yi = floatval($polygon[$i]['longitude']);
            $xj = floatval($polygon[$j]['latitude']);
            $yj = floatval($polygon[$j]['longitude']);
            $intersect = (($yi > $y) != ($yj > $y)) &&
                ($x < ($xj - $xi) * ($y - $yi) / ($yj - $yi + 0.0000001) + $xi);
            if ($intersect) $inside = !$inside;
        }
        return $inside;
    }
}

if (!function_exists('mptbm_check_transport_area_geo_fence')) {
function mptbm_check_transport_area_geo_fence($post_id, $operation_area_id, $start_place_coordinates, $end_place_coordinates) {
    $operation_area_type = get_post_meta($operation_area_id, "mptbm-operation-type", true);

    if ($operation_area_type === "fixed-operation-area-type") {
        $flat_operation_area_coordinates = get_post_meta($operation_area_id, "mptbm-coordinates-three", true);
        
        // Ensure it's an array before processing
        if (!is_array($flat_operation_area_coordinates)) {
            return;
        }

        // Convert flat array into array of associative arrays
        $operation_area_coordinates = [];
        for ($i = 0; $i < count($flat_operation_area_coordinates); $i += 2) {
            $operation_area_coordinates[] = ["latitude" => $flat_operation_area_coordinates[$i], "longitude" => $flat_operation_area_coordinates[$i + 1]];
        }
        ?>
        <script>
            var operation_area_coordinates = <?php echo wp_json_encode($operation_area_coordinates); ?>;
            var post_id = <?php echo wp_json_encode($post_id); ?>;
            var start_place_coordinates = <?php echo wp_json_encode($start_place_coordinates); ?>;
            var end_place_coordinates = <?php echo wp_json_encode($end_place_coordinates); ?>;
            var startInArea = geolib.isPointInPolygon(start_place_coordinates, operation_area_coordinates);
            var endInArea = geolib.isPointInPolygon(end_place_coordinates, operation_area_coordinates);
            if (startInArea && endInArea) {
                var selectorClass = `.mptbm_booking_item_${post_id}`;
                jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                document.cookie = selectorClass + '=' + selectorClass + ";path=/";
            }
        </script>
        <?php
    } else if ($operation_area_type === "geo-matched-operation-area-type") {
        $flat_operation_area_coordinates = get_post_meta($operation_area_id, "mptbm-coordinates-three", true);
        if (!is_array($flat_operation_area_coordinates)) {
            return;
        }
        $operation_area_coordinates = [];
        for ($i = 0; $i < count($flat_operation_area_coordinates); $i += 2) {
            $operation_area_coordinates[] = ["latitude" => $flat_operation_area_coordinates[$i], "longitude" => $flat_operation_area_coordinates[$i + 1]];
        }
        ?>
        <script>
            var operation_area_coordinates = <?php echo wp_json_encode($operation_area_coordinates); ?>;
            var post_id = <?php echo wp_json_encode($post_id); ?>;
            var start_place_coordinates = <?php echo wp_json_encode($start_place_coordinates); ?>;
            var end_place_coordinates = <?php echo wp_json_encode($end_place_coordinates); ?>;
            var startInArea = geolib.isPointInPolygon(start_place_coordinates, operation_area_coordinates);
            var endInArea = geolib.isPointInPolygon(end_place_coordinates, operation_area_coordinates);
            if (startInArea || endInArea) {
                var selectorClass = `.mptbm_booking_item_${post_id}`;
                jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                document.cookie = selectorClass + '=' + selectorClass + ";path=/";
            }
        </script>
        <?php
        // PHP-side: try to check if pickup or dropoff is inside polygon for logging
        $php_start_in_area = false;
        $php_end_in_area = false;
        if (is_array($start_place_coordinates) && isset($start_place_coordinates['latitude']) && isset($start_place_coordinates['longitude'])) {
            $php_start_in_area = pointInPolygon($start_place_coordinates, $operation_area_coordinates);
        }
        if (is_array($end_place_coordinates) && isset($end_place_coordinates['latitude']) && isset($end_place_coordinates['longitude'])) {
            $php_end_in_area = pointInPolygon($end_place_coordinates, $operation_area_coordinates);
        }
    } else {
        $flat_operation_area_coordinates_one = get_post_meta($operation_area_id, "mptbm-coordinates-one", true);
        $flat_operation_area_coordinates_two = get_post_meta($operation_area_id, "mptbm-coordinates-two", true);
        $operation_area_geo_direction = get_post_meta($operation_area_id, "mptbm-geo-fence-direction", true);

        // Ensure both arrays are valid before processing
        if (!is_array($flat_operation_area_coordinates_one) || !is_array($flat_operation_area_coordinates_two)) {
            return;
        }

        $operation_area_coordinates_one = [];
        $operation_area_coordinates_two = [];
        $geo_area_one = []; // JS geolib fallback
        $geo_area_two = []; // JS geolib fallback

        for ($i = 0; $i < count($flat_operation_area_coordinates_one); $i += 2) {
            $latitude  = $flat_operation_area_coordinates_one[$i];
            $longitude = $flat_operation_area_coordinates_one[$i + 1];
            $operation_area_coordinates_one[] = $latitude . " " . $longitude;
            $geo_area_one[] = ["latitude" => floatval($latitude), "longitude" => floatval($longitude)];
        }

        for ($i = 0; $i < count($flat_operation_area_coordinates_two); $i += 2) {
            $latitude  = $flat_operation_area_coordinates_two[$i];
            $longitude = $flat_operation_area_coordinates_two[$i + 1];
            $operation_area_coordinates_two[] = $latitude . " " . $longitude;
            $geo_area_two[] = ["latitude" => floatval($latitude), "longitude" => floatval($longitude)];
        }

        // FIX 1: Parse coordinates — handle both array and JSON-string inputs, and both key variants
        $start_coords = is_array($start_place_coordinates) ? $start_place_coordinates : json_decode(stripslashes($start_place_coordinates), true);
        $end_coords   = is_array($end_place_coordinates)   ? $end_place_coordinates   : json_decode(stripslashes($end_place_coordinates), true);

        $start_lat = is_array($start_coords) ? ($start_coords['latitude'] ?? $start_coords['lat'] ?? null) : null;
        $start_lng = is_array($start_coords) ? ($start_coords['longitude'] ?? $start_coords['lng'] ?? null) : null;
        $end_lat   = is_array($end_coords)   ? ($end_coords['latitude']   ?? $end_coords['lat']   ?? null) : null;
        $end_lng   = is_array($end_coords)   ? ($end_coords['longitude']  ?? $end_coords['lng']   ?? null) : null;

        // FIX 2: Close polygons so the ray-cast checks every edge including last→first
        $closed_one = $operation_area_coordinates_one;
        if (!empty($closed_one) && $closed_one[0] !== $closed_one[count($closed_one) - 1]) {
            $closed_one[] = $closed_one[0];
        }
        $closed_two = $operation_area_coordinates_two;
        if (!empty($closed_two) && $closed_two[0] !== $closed_two[count($closed_two) - 1]) {
            $closed_two[] = $closed_two[0];
        }

        $new_start = ($start_lat !== null && $start_lng !== null) ? ($start_lat . " " . $start_lng) : "0 0";
        $new_end   = ($end_lat   !== null && $end_lng   !== null) ? ($end_lat   . " " . $end_lng)   : "0 0";

        $pointLocation  = new pointLocation();
        $startInAreaOne = $pointLocation->pointInPolygon($new_start, $closed_one) !== "outside";
        $endInAreaOne   = $pointLocation->pointInPolygon($new_end,   $closed_one) !== "outside";
        $startInAreaTwo = $pointLocation->pointInPolygon($new_start, $closed_two) !== "outside";
        $endInAreaTwo   = $pointLocation->pointInPolygon($new_end,   $closed_two) !== "outside";

        $startInAreaOne = $startInAreaOne ? "true" : "false";
        $endInAreaOne   = $endInAreaOne   ? "true" : "false";
        $startInAreaTwo = $startInAreaTwo ? "true" : "false";
        $endInAreaTwo   = $endInAreaTwo   ? "true" : "false";

        // JS coordinates for geolib fallback (FIX 3)
        $start_for_js = ($start_lat !== null && $start_lng !== null) ? ["latitude" => floatval($start_lat), "longitude" => floatval($start_lng)] : null;
        $end_for_js   = ($end_lat   !== null && $end_lng   !== null) ? ["latitude" => floatval($end_lat),   "longitude" => floatval($end_lng)]   : null;

        if ($operation_area_geo_direction == "geo-fence-one-direction") {
            if ($startInAreaOne == "true" && $endInAreaTwo == "true") {
                session_start();
                $mptbm_geo_fence_increase_price_by = get_post_meta($operation_area_id, "mptbm-geo-fence-increase-price-by", true);
                if ($mptbm_geo_fence_increase_price_by == "geo-fence-fixed-price") {
                    $mptbm_geo_fence_price_amount = get_post_meta($operation_area_id, "mptbm-geo-fence-fixed-price-amount", true);
                    $_SESSION["geo_fence_post_" . $post_id] = [$mptbm_geo_fence_price_amount, $mptbm_geo_fence_increase_price_by];
                } else {
                    $mptbm_geo_fence_price_amount = get_post_meta($operation_area_id, "mptbm-geo-fence-percentage-amount", true);
                    $_SESSION["geo_fence_post_" . $post_id] = [$mptbm_geo_fence_price_amount, $mptbm_geo_fence_increase_price_by];
                }
                ?>
                <script>
                    var post_id = <?php echo wp_json_encode($post_id); ?>;
                    var selectorClass = `.mptbm_booking_item_${post_id}`;
                    jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                    document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                </script>
                <?php session_write_close();
            } elseif ($startInAreaOne == "true" && $endInAreaOne == "true") {
                // Both in area one - no surcharge for this route. Clear any surcharge left over
                // from a previous search in this session, or it would silently carry over here.
                if (session_status() === PHP_SESSION_NONE) session_start();
                unset($_SESSION["geo_fence_post_" . $post_id]);
                session_write_close();
                ?>
                <script>
                    var post_id = <?php echo wp_json_encode($post_id); ?>;
                    var selectorClass = `.mptbm_booking_item_${post_id}`;
                    jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                    document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                </script>
            <?php } else {
                // No direct PHP-side match - falls back to a client-side geolib re-check.
                // Also not a surcharge route, so clear any stale surcharge from before.
                if (session_status() === PHP_SESSION_NONE) session_start();
                unset($_SESSION["geo_fence_post_" . $post_id]);
                session_write_close();
                ?>
                <script>
                (function() {
                    var geoAreaOne  = <?php echo wp_json_encode($geo_area_one); ?>;
                    var geoAreaTwo  = <?php echo wp_json_encode($geo_area_two); ?>;
                    var startCoords = <?php echo wp_json_encode($start_for_js); ?>;
                    var endCoords   = <?php echo wp_json_encode($end_for_js); ?>;
                    if (startCoords && endCoords && typeof geolib !== 'undefined') {
                        var sInOne = geolib.isPointInPolygon(startCoords, geoAreaOne);
                        var eInTwo = geolib.isPointInPolygon(endCoords,   geoAreaTwo);
                        var eInOne = geolib.isPointInPolygon(endCoords,   geoAreaOne);
                        if ((sInOne && eInTwo) || (sInOne && eInOne)) {
                            var selectorClass = '.mptbm_booking_item_<?php echo intval($post_id); ?>';
                            jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                            document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                        }
                    }
                })();
                </script>
            <?php }
        } else {
            if ($startInAreaOne == "true" && $endInAreaTwo == "true") {
                session_start();
                $mptbm_geo_fence_increase_price_by = get_post_meta($operation_area_id, "mptbm-geo-fence-increase-price-by", true);
                if ($mptbm_geo_fence_increase_price_by == "geo-fence-fixed-price") {
                    $mptbm_geo_fence_price_amount = get_post_meta($operation_area_id, "mptbm-geo-fence-fixed-price-amount", true);
                    $_SESSION["geo_fence_post_" . $post_id] = [$mptbm_geo_fence_price_amount, $mptbm_geo_fence_increase_price_by];
                } else {
                    $mptbm_geo_fence_price_amount = get_post_meta($operation_area_id, "mptbm-geo-fence-percentage-amount", true);
                    $_SESSION["geo_fence_post_" . $post_id] = [$mptbm_geo_fence_price_amount, $mptbm_geo_fence_increase_price_by];
                }
                ?>
                <script>
                    var post_id = <?php echo wp_json_encode($post_id); ?>;
                    var selectorClass = `.mptbm_booking_item_${post_id}`;
                    jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                    document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                </script>
                <?php session_write_close();
            } elseif ($startInAreaTwo == "true" && $endInAreaOne == "true") {
                session_start();
                $mptbm_geo_fence_increase_price_by = get_post_meta($operation_area_id, "mptbm-geo-fence-increase-price-by", true);
                if ($mptbm_geo_fence_increase_price_by == "geo-fence-fixed-price") {
                    $mptbm_geo_fence_price_amount = get_post_meta($operation_area_id, "mptbm-geo-fence-fixed-price-amount", true);
                    $_SESSION["geo_fence_post_" . $post_id] = [$mptbm_geo_fence_price_amount, $mptbm_geo_fence_increase_price_by];
                } else {
                    $mptbm_geo_fence_price_amount = get_post_meta($operation_area_id, "mptbm-geo-fence-percentage-amount", true);
                    $_SESSION["geo_fence_post_" . $post_id] = [$mptbm_geo_fence_price_amount, $mptbm_geo_fence_increase_price_by];
                }
                ?>
                <script>
                    var post_id = <?php echo wp_json_encode($post_id); ?>;
                    var selectorClass = `.mptbm_booking_item_${post_id}`;
                    jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                    document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                </script>
                <?php session_write_close();
            } elseif ($startInAreaOne == "true" && $endInAreaOne == "true") {
                // Show transport when both start and end are in area one - no surcharge for this
                // route, so clear any surcharge left over from a previous search this session.
                if (session_status() === PHP_SESSION_NONE) session_start();
                unset($_SESSION["geo_fence_post_" . $post_id]);
                session_write_close();
                ?>
                <script>
                    var post_id = <?php echo wp_json_encode($post_id); ?>;
                    var selectorClass = `.mptbm_booking_item_${post_id}`;
                    jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                    document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                </script>
                <?php
            } elseif ($startInAreaTwo == "true" && $endInAreaTwo == "true") {
                // Show transport when both start and end are in area two - same as above, clear
                // any stale surcharge from a previous search this session.
                if (session_status() === PHP_SESSION_NONE) session_start();
                unset($_SESSION["geo_fence_post_" . $post_id]);
                session_write_close();
                ?>
                <script>
                    var post_id = <?php echo wp_json_encode($post_id); ?>;
                    var selectorClass = `.mptbm_booking_item_${post_id}`;
                    jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                    document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                </script>
                <?php
            } else {
                // No direct PHP-side match - falls back to a client-side geolib re-check.
                // Also not a surcharge route, so clear any stale surcharge from before.
                if (session_status() === PHP_SESSION_NONE) session_start();
                unset($_SESSION["geo_fence_post_" . $post_id]);
                session_write_close();
                ?>
                <script>
                (function() {
                    var geoAreaOne  = <?php echo wp_json_encode($geo_area_one); ?>;
                    var geoAreaTwo  = <?php echo wp_json_encode($geo_area_two); ?>;
                    var startCoords = <?php echo wp_json_encode($start_for_js); ?>;
                    var endCoords   = <?php echo wp_json_encode($end_for_js); ?>;
                    if (startCoords && endCoords && typeof geolib !== 'undefined') {
                        var sInOne = geolib.isPointInPolygon(startCoords, geoAreaOne);
                        var eInTwo = geolib.isPointInPolygon(endCoords,   geoAreaTwo);
                        var sInTwo = geolib.isPointInPolygon(startCoords, geoAreaTwo);
                        var eInOne = geolib.isPointInPolygon(endCoords,   geoAreaOne);
                        if ((sInOne && eInTwo) || (sInTwo && eInOne) || (sInOne && eInOne) || (sInTwo && eInTwo)) {
                            var selectorClass = '.mptbm_booking_item_<?php echo intval($post_id); ?>';
                            jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                            document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                        }
                    }
                })();
                </script>
            <?php }
        }
    }
}
}
if (!function_exists('mptbm_check_fixed_distance_area')) {
function mptbm_check_fixed_distance_area($post_id, $operation_area_id, $start_place_coordinates, $end_place_coordinates, $price_based) {
    // Only apply for fixed_distance pricing
    if ($price_based !== 'fixed_distance' && $price_based !== 'fixed_map') {
        return false;
    }
    $operation_area_type = get_post_meta($operation_area_id, "mptbm-operation-type", true);

    // Determine meta key based on operation type
    if ($operation_area_type === "geo-matched-operation-area-type") {
        $coord_key = "mptbm-coordinates-four";
    } elseif ($operation_area_type === "geo-fence-operation-area-type") {
        $coord_key = "mptbm-coordinates-one";
    } else {
        // Default: fixed-operation-area-type (single polygon) or unset
        $coord_key = "mptbm-coordinates-three";
    }

    $flat_operation_area_coordinates = get_post_meta($operation_area_id, $coord_key, true);
    if (!is_array($flat_operation_area_coordinates)) {
        return false;
    }
    // Convert to polygon format
    $operation_area_coordinates = [];
    for ($i = 0; $i < count($flat_operation_area_coordinates); $i += 2) {
        $operation_area_coordinates[] = ["latitude" => $flat_operation_area_coordinates[$i], "longitude" => $flat_operation_area_coordinates[$i + 1]];
    }
    // Check if BOTH pickup and dropoff are in polygon

    $start_coords = is_array($start_place_coordinates) ? $start_place_coordinates : json_decode(stripslashes($start_place_coordinates), true);
    $end_coords = is_array($end_place_coordinates) ? $end_place_coordinates : json_decode(stripslashes($end_place_coordinates), true);

    $start_in_area = false;
    $end_in_area = false;
    if (is_array($start_coords)) {
        $start_in_area = pointInPolygon($start_coords, $operation_area_coordinates);
    }
    if (is_array($end_coords)) {
        $end_in_area = pointInPolygon($end_coords, $operation_area_coordinates);
    }

    if ($start_in_area && $end_in_area) {
        return 'full';
    } elseif ($start_in_area || $end_in_area) {
        return 'partial';
    }

    return false;
}
}



if (!function_exists('wptbm_get_schedule')) {
function wptbm_get_schedule($post_id, $days_name, $selected_day,$start_time_schedule, $return_time_schedule, $start_place_coordinates, $end_place_coordinates, $price_based) {
    
    $timestamp = strtotime($selected_day);
    $selected_day = date('l', $timestamp);
    
    // Check & destroy transport session if exist. Guard on headers_sent() too: this
    // template can render after output has begun, where session_start() would warn.
    if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
        session_start();
    }
    if (isset($_SESSION["mptbm_fixed_distance_match_" . $post_id])) {
        unset($_SESSION["mptbm_fixed_distance_match_" . $post_id]);
    }
    if (isset($_SESSION["mptbm_operation_area_match_" . $post_id])) {
        unset($_SESSION["mptbm_operation_area_match_" . $post_id]);
    }
    
    //Get operation area id
    $operation_area_ids = get_post_meta($post_id, "mptbm_selected_operation_areas", true);

    //Schedule array
    $schedule = [];
    
    if ($operation_area_ids && $price_based !== "manual" && $price_based !== "fixed_zone" && $price_based !== "fixed_zone_dropoff") {
        // Handle multiple operation areas
        if (is_array($operation_area_ids)) {
            $is_in_any_area = false;
            $geo_fence_matches = array();
            $geo_fence_area_seen = false;
            $multi_intercity_enabled = (bool) apply_filters('mptbm_enable_multi_intercity_areas', false);
            $transport_operation_type = get_post_meta($post_id, 'mptbm_operation_area_type', true);
            // Inclusive vehicles resolve to $price_based === 'dynamic' for search matching
            // (see MPTBM_Transport_Search::vehicle_search_price_mode()), so without this
            // flag they'd fall through to the generic "both pickup and dropoff must be in
            // area" branch below - even when the admin picked "Pickup In" - and that branch
            // relies on a client-side geolib check that's broken (coordinates get
            // wp_json_encode()'d as an already-JSON string, so it always evaluates false).
            // Scoped to Inclusive only: distance/duration/distance_duration keep their
            // existing (unfixed) behavior untouched.
            $vehicle_price_based_meta = get_post_meta($post_id, 'mptbm_price_based', true);
            $is_inclusive_dynamic = ($price_based === 'dynamic' && $vehicle_price_based_meta === 'inclusive');
            foreach ($operation_area_ids as $operation_area_id) {
                if ($transport_operation_type === 'fixed-map-operation-area-type' && ($price_based === 'fixed_map' || $is_inclusive_dynamic)) {
                    // Get coordinates for this area dynamically
                    $area_type = get_post_meta($operation_area_id, 'mptbm-operation-type', true);
                    $coord_key = 'mptbm-coordinates-three';
                    if ($area_type === 'geo-matched-operation-area-type') {
                        $coord_key = 'mptbm-coordinates-four';
                    } elseif ($area_type === 'geo-fence-operation-area-type') {
                        $coord_key = 'mptbm-coordinates-one'; // Use the first one for intercity
                    }

                    $flat_operation_area_coordinates = get_post_meta($operation_area_id, $coord_key, true);

                    if (is_array($flat_operation_area_coordinates)) {
                        $operation_area_coordinates = [];
                        for ($i = 0; $i < count($flat_operation_area_coordinates); $i += 2) {
                            $operation_area_coordinates[] = ["latitude" => $flat_operation_area_coordinates[$i], "longitude" => $flat_operation_area_coordinates[$i + 1]];
                        }

                        $start_coords = is_array($start_place_coordinates) ? $start_place_coordinates : (json_decode($start_place_coordinates, true) ?: json_decode(stripslashes($start_place_coordinates), true));
                        $end_coords = is_array($end_place_coordinates) ? $end_place_coordinates : (json_decode($end_place_coordinates, true) ?: json_decode(stripslashes($end_place_coordinates), true));

                        $start_in_area = false;
                        $end_in_area = false;
                        if (is_array($start_coords)) { $start_in_area = pointInPolygon($start_coords, $operation_area_coordinates); }
                        if (is_array($end_coords)) { $end_in_area = pointInPolygon($end_coords, $operation_area_coordinates); }

                        if ($start_in_area) {
                            $is_in_any_area = true;
                            $_SESSION["mptbm_fixed_distance_match_" . $post_id] = $end_in_area ? 'full' : 'partial';
                            if ($is_inclusive_dynamic) {
                                // Lets get_price()'s Inclusive branch look up this area's
                                // per_km/per_hour override instead of the vehicle's flat rate.
                                $_SESSION["mptbm_operation_area_match_" . $post_id] = $operation_area_id;
                            }
                            ?>
                            <script>
                                var selectorClass = `.mptbm_booking_item_<?php echo $post_id; ?>`;
                                jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                                document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                            </script>
                            <?php
                            break;
                        }
                    }
                    continue;
                }
                if ($price_based === 'fixed_distance' || $price_based === 'fixed_map') {
                    $match_type = mptbm_check_fixed_distance_area($post_id, $operation_area_id, $start_place_coordinates, $end_place_coordinates, $price_based);
                    if ($match_type) {
                        // For fixed_map with 'both in' operation type, only a full match counts
                        if ($price_based === 'fixed_map' && $transport_operation_type === 'fixed-operation-area-type' && $match_type !== 'full') {
                            continue;
                        }
                        $is_in_any_area = true;
                        $_SESSION["mptbm_fixed_distance_match_" . $post_id] = $match_type;

                        $_SESSION["mptbm_operation_area_match_" . $post_id] = $operation_area_id;

                        ?>
                        <script>
                            var selectorClass = `.mptbm_booking_item_<?php echo $post_id; ?>`;
                            jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                            document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                        </script>
                        <?php
                        break;
                    }
                    continue;
                }
                $operation_area_type = get_post_meta($operation_area_id, "mptbm-operation-type", true);
                if ($transport_operation_type === "geo-matched-operation-area-type") {
                    // Geo-matched logic: show if either pickup or dropoff is in the area
                    $flat_operation_area_coordinates = get_post_meta($operation_area_id, "mptbm-coordinates-three", true);
                    if (is_array($flat_operation_area_coordinates)) {
                        $operation_area_coordinates = [];
                        for ($i = 0; $i < count($flat_operation_area_coordinates); $i += 2) {
                            $operation_area_coordinates[] = ["latitude" => $flat_operation_area_coordinates[$i], "longitude" => $flat_operation_area_coordinates[$i + 1]];
                        }
                        $php_start_in_area = false;
                        $php_end_in_area = false;
                        if (is_array($start_place_coordinates) && isset($start_place_coordinates['latitude']) && isset($start_place_coordinates['longitude'])) {
                            $php_start_in_area = pointInPolygon($start_place_coordinates, $operation_area_coordinates);
                        }
                        if (is_array($end_place_coordinates) && isset($end_place_coordinates['latitude']) && isset($end_place_coordinates['longitude'])) {
                            $php_end_in_area = pointInPolygon($end_place_coordinates, $operation_area_coordinates);
                        }
                        if ($php_start_in_area || $php_end_in_area) {
                            $is_in_any_area = true;
                            ?>
                            <script>
                                var selectorClass = `.mptbm_booking_item_<?php echo $post_id; ?>`;
                                jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                                document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                            </script>
                            <?php
                        }
                    }
                } elseif ($operation_area_type === "geo-fence-operation-area-type") {
                    if ($multi_intercity_enabled) {
                        $geo_fence_area_seen = true;
                        $geo_eval = MPTBM_Function::evaluate_geo_fence_area($operation_area_id, $start_place_coordinates, $end_place_coordinates);
                        if (!empty($geo_eval['covers_trip'])) {
                            $is_in_any_area = true;
                            ?>
                            <script>
                                var post_id = <?php echo wp_json_encode($post_id); ?>;
                                var selectorClass = `.mptbm_booking_item_${post_id}`;
                                jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                                document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                            </script>
                            <?php
                            if (!empty($geo_eval['is_surcharge'])) {
                                $geo_fence_matches[] = array(
                                    'area_id' => $geo_eval['area_id'],
                                    'amount'  => $geo_eval['amount'],
                                    'type'    => $geo_eval['price_type'],
                                );
                            }
                        }
                    } else {
                        mptbm_check_transport_area_geo_fence($post_id, $operation_area_id, $start_place_coordinates, $end_place_coordinates);
                        $is_in_any_area = true;
                    }
                } else {
                    $flat_operation_area_coordinates = get_post_meta($operation_area_id, "mptbm-coordinates-three", true);
                    if (is_array($flat_operation_area_coordinates)) {
                        $operation_area_coordinates = [];
                        for ($i = 0; $i < count($flat_operation_area_coordinates); $i += 2) {
                            $operation_area_coordinates[] = ["latitude" => $flat_operation_area_coordinates[$i], "longitude" => $flat_operation_area_coordinates[$i + 1]];
                        }
                        if ($is_inclusive_dynamic) {
                            // Reliable PHP-side "Both In" check for Inclusive vehicles only -
                            // the JS geolib fallback below (used by distance/duration/
                            // distance_duration) is left exactly as-is.
                            // Coordinates normally arrive as a real PHP array here (jQuery
                            // serializes the JS {latitude,longitude} object with bracket
                            // notation), but fall back to decoding a JSON-string form too -
                            // trying it raw first, then stripslashes()'d, since WordPress's
                            // wp_magic_quotes() slashes $_POST and a plain json_decode() of
                            // that slashed string silently returns null.
                            $inclusive_start_coords = is_array($start_place_coordinates) ? $start_place_coordinates : (json_decode($start_place_coordinates, true) ?: json_decode(stripslashes($start_place_coordinates), true));
                            $inclusive_end_coords = is_array($end_place_coordinates) ? $end_place_coordinates : (json_decode($end_place_coordinates, true) ?: json_decode(stripslashes($end_place_coordinates), true));
                            $inclusive_start_in = is_array($inclusive_start_coords) ? pointInPolygon($inclusive_start_coords, $operation_area_coordinates) : false;
                            $inclusive_end_in = is_array($inclusive_end_coords) ? pointInPolygon($inclusive_end_coords, $operation_area_coordinates) : false;
                            if ($inclusive_start_in && $inclusive_end_in) {
                                $is_in_any_area = true;
                                $_SESSION["mptbm_operation_area_match_" . $post_id] = $operation_area_id;
                                ?>
                                <script>
                                    var selectorClass = `.mptbm_booking_item_<?php echo $post_id; ?>`;
                                    jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                                    document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                                </script>
                                <?php
                            }
                        } else {
                        ?>
                        <script>
                            var operation_area_coordinates = <?php echo wp_json_encode($operation_area_coordinates); ?>;
                            var post_id = <?php echo wp_json_encode($post_id); ?>;
                            var start_place_coordinates = <?php echo wp_json_encode($start_place_coordinates); ?>;
                            var end_place_coordinates = <?php echo wp_json_encode($end_place_coordinates); ?>;
                            var startInArea = geolib.isPointInPolygon(start_place_coordinates, operation_area_coordinates);
                            var endInArea = geolib.isPointInPolygon(end_place_coordinates, operation_area_coordinates);
                            if (startInArea && endInArea) {
                                var selectorClass = `.mptbm_booking_item_${post_id}`;
                                jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                                document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                                <?php $is_in_any_area = true; ?>
                            }
                            <?php } ?>
                        </script>
                        <?php
                    }
                }
            }

            if ($geo_fence_area_seen && $multi_intercity_enabled) {
                if (session_status() === PHP_SESSION_NONE) {
                    session_start();
                }
                $_SESSION['geo_fence_matches_' . $post_id] = $geo_fence_matches;
                if (!empty($geo_fence_matches)) {
                    $_SESSION['geo_fence_post_' . $post_id] = array($geo_fence_matches[0]['amount'], $geo_fence_matches[0]['type']);
                } else {
                    unset($_SESSION['geo_fence_post_' . $post_id]);
                }
                session_write_close();
                do_action('mptbm_geo_fence_areas_evaluated', $post_id, $geo_fence_matches, $start_place_coordinates, $end_place_coordinates);
            }

            if (!$is_in_any_area) {
                if ($price_based === 'fixed_distance' || $price_based === 'fixed_map') {
                    return false;
                }
                ?>
                <script>
                    var post_id = <?php echo wp_json_encode($post_id); ?>;
                    var selectorClass = `.mptbm_booking_item_${post_id}`;
                    jQuery(selectorClass).addClass('mptbm_booking_item_hidden');
                </script>
                <?php
            }
        } else {
            // Single operation area
            if ($price_based === 'fixed_distance' || $price_based === 'fixed_map') {
                $match_type = mptbm_check_fixed_distance_area($post_id, $operation_area_ids, $start_place_coordinates, $end_place_coordinates, $price_based);
                if ($match_type) {
                    // For fixed_map with 'both in' operation type, only a full match (both in area) counts
                    $transport_operation_type_single = get_post_meta($post_id, 'mptbm_operation_area_type', true);
                    if ($price_based === 'fixed_map' && $transport_operation_type_single === 'fixed-operation-area-type' && $match_type !== 'full') {
                        return false;
                    }
                    $is_in_any_area = true;
                    $_SESSION["mptbm_fixed_distance_match_" . $post_id] = $match_type;
                    ?>
                    <script>
                        var selectorClass = `.mptbm_booking_item_<?php echo $post_id; ?>`;
                        jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                        document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                    </script>
                    <?php
                } else {
                    return false;
                }
            } else {
                if (apply_filters('mptbm_enable_multi_intercity_areas', false)) {
                    $geo_eval = MPTBM_Function::evaluate_geo_fence_area($operation_area_ids, $start_place_coordinates, $end_place_coordinates);
                    if (session_status() === PHP_SESSION_NONE) {
                        session_start();
                    }
                    if (!empty($geo_eval['covers_trip'])) {
                        ?>
                        <script>
                            var post_id = <?php echo wp_json_encode($post_id); ?>;
                            var selectorClass = `.mptbm_booking_item_${post_id}`;
                            jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
                            document.cookie = selectorClass + '=' + selectorClass + ";path=/";
                        </script>
                        <?php
                    }
                    if (!empty($geo_eval['is_surcharge'])) {
                        $single_match = array(
                            array(
                                'area_id' => $geo_eval['area_id'],
                                'amount'  => $geo_eval['amount'],
                                'type'    => $geo_eval['price_type'],
                            ),
                        );
                        $_SESSION['geo_fence_matches_' . $post_id] = $single_match;
                        $_SESSION['geo_fence_post_' . $post_id] = array($geo_eval['amount'], $geo_eval['price_type']);
                    } else {
                        $_SESSION['geo_fence_matches_' . $post_id] = array();
                        unset($_SESSION['geo_fence_post_' . $post_id]);
                    }
                    session_write_close();
                    do_action('mptbm_geo_fence_areas_evaluated', $post_id, $_SESSION['geo_fence_matches_' . $post_id], $start_place_coordinates, $end_place_coordinates);
                } else {
                    mptbm_check_transport_area_geo_fence($post_id, $operation_area_ids, $start_place_coordinates, $end_place_coordinates);
                }
            }
        }
    } else {
        if ($price_based === 'fixed_distance' || $price_based === 'fixed_map') {
            return false;
        }
        ?>
        <script>
            var post_id = <?php echo wp_json_encode($post_id); ?>;
            var selectorClass = `.mptbm_booking_item_${post_id}`;
            jQuery(selectorClass).removeClass('mptbm_booking_item_hidden');
            var vehicaleItemClass = `.mptbm_booking_item_${post_id}`;
            document.cookie = vehicaleItemClass +'='+  vehicaleItemClass+";path=/";
        </script>
        <?php
    }
    
    // Check if transport is available for all time. Default to 'on' (24-hour) when
    // never explicitly saved, same as everywhere else in the plugin (the vehicle
    // editor's toggle itself, Admin/MPTBM_Transportation.php, etc. all default this
    // meta to 'on' via get_post_info()/get_post_meta(..., true) with a default).
    // The previous `get_post_meta($post_id, 'mptbm_available_for_all_time')` call
    // (no `true`, no default) returned an empty array for any vehicle that had
    // never had this field saved, so `$available_all_time[0]` was null - not 'on' -
    // and such vehicles silently fell through to the custom-schedule branch below
    // with no schedule configured, making them vanish from every search result.
    $available_all_time = get_post_meta($post_id, 'mptbm_available_for_all_time', true);
    if ($available_all_time === '' || $available_all_time === 'on') {
        return true;
    }
    
    // Get default times
    $default_start_time = get_post_meta($post_id, "mptbm_default_start_time", true);
    $default_end_time = get_post_meta($post_id, "mptbm_default_end_time", true);
    
    
    // Build schedule array with proper default handling
    foreach ($days_name as $name) {
        $start_time = get_post_meta($post_id, "mptbm_" . $name . "_start_time", true);
        $end_time = get_post_meta($post_id, "mptbm_" . $name . "_end_time", true);
        
        // If day-specific times are empty, use default times
        if($start_time == '' || $start_time == 'default'){
            $start_time = $default_start_time;
        } else {
        }
        
        if($end_time == '' || $end_time == 'default'){
            $end_time = $default_end_time;
        } else {
        }
        
        // Only add to schedule if we have valid times
        if ($start_time !== "" && $end_time !== "" && $start_time !== null && $end_time !== null) {
            $schedule[$name] = [floatval($start_time), floatval($end_time)];
        }
        
    }
    
    // Check if the selected day matches any schedule
    $selected_day_lower = strtolower($selected_day);
    
    foreach ($schedule as $day => $times) {
        $day_start_time = $times[0];
        $day_end_time = $times[1];
        $day_lower = strtolower($day);
        
        if($selected_day_lower == $day_lower){ 
            $is_overnight = $day_start_time > $day_end_time;
            $start_valid = false;

            if ($is_overnight) {
                $start_valid = ($start_time_schedule >= $day_start_time) || ($start_time_schedule <= $day_end_time);
            } else {
                $start_valid = ($start_time_schedule >= $day_start_time) && ($start_time_schedule <= $day_end_time);
            }

            // Check if start time is within the schedule
            if ($start_valid) {
                // If return time is specified, check it too
                if (isset($return_time_schedule) && $return_time_schedule !== "" && $return_time_schedule !== null) {
                    $return_valid = false;
                    if ($is_overnight) {
                        $return_valid = ($return_time_schedule >= $day_start_time) || ($return_time_schedule <= $day_end_time);
                    } else {
                        $return_valid = ($return_time_schedule >= $day_start_time) && ($return_time_schedule <= $day_end_time);
                    }

                    if ($return_valid) {
                        return true;
                    }
                } else {
                    return true;
                }
            }
        }
    }
    
    // If no specific day schedule found, check if we should use default times
    if (empty($schedule) || !isset($schedule[$selected_day_lower])) {
        if ($default_start_time !== "" && $default_end_time !== "" && $default_start_time !== null && $default_end_time !== null) {
            $def_start = floatval($default_start_time);
            $def_end = floatval($default_end_time);
            
            $is_overnight = $def_start > $def_end;
            $start_valid = false;
            
            if ($is_overnight) {
                $start_valid = ($start_time_schedule >= $def_start) || ($start_time_schedule <= $def_end);
            } else {
                $start_valid = ($start_time_schedule >= $def_start) && ($start_time_schedule <= $def_end);
            }

            if ($start_valid) {
                 if (isset($return_time_schedule) && $return_time_schedule !== "" && $return_time_schedule !== null) {
                    $return_valid = false;
                    if ($is_overnight) {
                        $return_valid = ($return_time_schedule >= $def_start) || ($return_time_schedule <= $def_end);
                    } else {
                        $return_valid = ($return_time_schedule >= $def_start) && ($return_time_schedule <= $def_end);
                    }
                    
                    if ($return_valid) {
                        return true;
                    }
                } else {
                    return true;
                }
            }
        }
    }
    
    return false;
}
}
$start_date = isset($_POST["start_date"]) ? sanitize_text_field($_POST["start_date"]) : "";

$start_time_schedule = isset($_POST["start_time"]) ? sanitize_text_field($_POST["start_time"]) : "";
$start_time = isset($_POST["start_time"]) ? sanitize_text_field($_POST["start_time"]) : "";

// NOTE: this used to stash $start_time and $start_date into two site-wide
// transients ('start_time_schedule_transient' / 'start_date_transient') on every
// single search. Nothing in the plugin - free or pro - ever read them back, and
// they were written with no expiry, so they persisted forever holding whichever
// visitor searched last. That is one global slot shared by every concurrent
// customer, rewritten on each request: a stale date long after the search that
// set it, and a DB write per search for a value nobody consumes. The per-request
// values live in $start_date / $start_time below (and, for anything that needs
// them after the request, in the session search context set by
// MPTBM_Function::set_search_context()), so the transients are simply removed.

if ($start_time !== "") {
    if ($start_time !== "0") {

        if (strpos($start_time, ':') !== false) {
            // Already formatted as H:i by the search form's data-time attribute; keep the real minutes.
            $time_parts = explode(':', $start_time);
            $hours = (int) $time_parts[0];
            $minutes = isset($time_parts[1]) ? (int) $time_parts[1] : 0;
        } else {
            // Convert start time to hours and minutes
            $time_parts = explode('.', $start_time);
            $hours = isset($time_parts[0]) ? $time_parts[0] : 0;
            $decimal_part = isset($time_parts[1]) ? $time_parts[1] : 0;
            $interval_time = MPTBM_Function::get_general_settings('mptbm_pickup_interval_time');

            if ($interval_time == "5" || $interval_time == "15") {
                    if($decimal_part != 3){
                        $minutes = isset($decimal_part) ? (int) $decimal_part * 1 : 0; // Multiply by 1 to convert to minutes
                    }else{
                        $minutes = isset($decimal_part) ? (int) $decimal_part * 10 : 0; // Multiply by 1 to convert to minutes
                    }



            }else {
                $minutes = isset($decimal_part) ? (int) $decimal_part * 1 : 0; // Multiply by 10 to convert to minutes
            }
        }

    } else {
        $hours = 0;
        $minutes = 0;
    }
} else {
    $hours = 0;
    $minutes = 0;
}

// Format hours and minutes
$start_time_formatted = sprintf('%02d:%02d', $hours, $minutes);


// Combine date and time if both are available
$date = $start_date ? gmdate("Y-m-d", strtotime($start_date)) : "";
if ($date && $start_time !== "") {
    $date .= " " . $start_time_formatted;
}

$start_place = isset($_POST["start_place"]) ? sanitize_text_field(wp_unslash($_POST["start_place"])) : "";
$start_place_coordinates = isset($_POST["start_place_coordinates"]) ? $_POST["start_place_coordinates"] : "";
$end_place_coordinates = isset($_POST["end_place_coordinates"]) ? $_POST["end_place_coordinates"] : "";
$end_place = isset($_POST["end_place"]) ? sanitize_text_field(wp_unslash($_POST["end_place"])) : "";
$extra_stop_place_raw = isset($_POST["mptbm_extra_stop_place"]) ? $_POST["mptbm_extra_stop_place"] : "";
$extra_stop_places = [];
if (is_array($extra_stop_place_raw)) {
    foreach ($extra_stop_place_raw as $mptbm_stop) {
        $mptbm_stop = sanitize_text_field($mptbm_stop);
        if ($mptbm_stop !== "") {
            $extra_stop_places[] = $mptbm_stop;
        }
    }
} elseif ($extra_stop_place_raw !== "") {
    $extra_stop_places[] = sanitize_text_field($extra_stop_place_raw);
}
// Kept for any older code still expecting a single combined string.
$extra_stop_place = implode(', ', $extra_stop_places);
$mptbm_original_price_base = isset($_POST["mptbm_original_price_base"]) ? sanitize_text_field($_POST["mptbm_original_price_base"]) : "";



$two_way = isset($_POST["two_way"]) ? absint($_POST["two_way"]) : 1;
$waiting_time = isset($_POST["waiting_time"]) ? sanitize_text_field($_POST["waiting_time"]) : 0;
$fixed_time = isset($_POST["fixed_time"]) ? sanitize_text_field($_POST["fixed_time"]) : "";
$return_time_schedule=null;

$price_based = sanitize_text_field($_POST["price_based"]);

// For fixed_zone_dropoff, we need to pass start_place_coordinates as geo_fence_coords to get_price/location_exit
// because the geo-fence check needs the searched pickup coordinates
// For fixed_zone, we pass end_place_coordinates as geo_fence_coords (searched dropoff coordinates)
$geo_fence_coords = null;
if ($price_based === 'fixed_zone_dropoff' && !empty($start_place_coordinates)) {
    if (is_array($start_place_coordinates)) {
        $geo_fence_coords = $start_place_coordinates;
    } else {
        // Handle JSON string - WordPress may add slashes, so try both ways
        $decoded = json_decode($start_place_coordinates, true);
        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            // Try with stripslashes in case WordPress added slashes
            $decoded = json_decode(stripslashes($start_place_coordinates), true);
        }
        // Validate the decoded data has the required keys
        if ($decoded && (isset($decoded['latitude']) || isset($decoded['lat'])) && (isset($decoded['longitude']) || isset($decoded['lng']))) {
            $geo_fence_coords = $decoded;
        } else {
            // Last resort: try to extract coordinates from the string directly
            if (preg_match('/"latitude":([\d.]+).*"longitude":([\d.]+)/', $start_place_coordinates, $matches)) {
                $geo_fence_coords = ['latitude' => floatval($matches[1]), 'longitude' => floatval($matches[2])];
            } elseif (preg_match('/"lat":([\d.]+).*"lng":([\d.]+)/', $start_place_coordinates, $matches)) {
                $geo_fence_coords = ['lat' => floatval($matches[1]), 'lng' => floatval($matches[2])];
            }
        }
    }
} elseif (($price_based === 'fixed_zone') && !empty($end_place_coordinates)) {
    if (is_array($end_place_coordinates)) {
        $geo_fence_coords = $end_place_coordinates;
    } else {
        // Handle JSON string - WordPress may add slashes, so try both ways
        $decoded = json_decode($end_place_coordinates, true);
        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            // Try with stripslashes in case WordPress added slashes
            $decoded = json_decode(stripslashes($end_place_coordinates), true);
        }
        // Validate the decoded data has the required keys
        if ($decoded && (isset($decoded['latitude']) || isset($decoded['lat'])) && (isset($decoded['longitude']) || isset($decoded['lng']))) {
            $geo_fence_coords = $decoded;
        } else {
            // Last resort: try to extract coordinates from the string directly
            if (preg_match('/"latitude":([\d.]+).*"longitude":([\d.]+)/', $end_place_coordinates, $matches)) {
                $geo_fence_coords = ['latitude' => floatval($matches[1]), 'longitude' => floatval($matches[2])];
            } elseif (preg_match('/"lat":([\d.]+).*"lng":([\d.]+)/', $end_place_coordinates, $matches)) {
                $geo_fence_coords = ['lat' => floatval($matches[1]), 'lng' => floatval($matches[2])];
            }
        }
    }
}


if ($two_way > 1 && MP_Global_Function::get_settings("mptbm_general_settings", "enable_return_in_different_date") == "yes") {
    $return_date = isset($_POST["return_date"]) ? sanitize_text_field($_POST["return_date"]) : "";
    $return_time = isset($_POST["return_time"]) ? sanitize_text_field($_POST["return_time"]): "";
    
    $return_time_schedule = isset($_POST["return_time"]) ? sanitize_text_field($_POST["return_time"]) : "";
    
    if ($return_time !== "") {
        if ($return_time !== "0") {

            if (strpos($return_time, ':') !== false) {
                // Already formatted as H:i by the search form's data-time attribute; keep the real minutes.
                $time_parts = explode(':', $return_time);
                $hours = (int) $time_parts[0];
                $minutes = isset($time_parts[1]) ? (int) $time_parts[1] : 0;
            } else {
                // Convert return time to hours and minutes
                $time_parts = explode('.', $return_time);
                $hours = isset($time_parts[0]) ? $time_parts[0] : 0;
                $decimal_part = isset($time_parts[1]) ? $time_parts[1] : 0;
                $interval_time = MPTBM_Function::get_general_settings('mptbm_pickup_interval_time');

                if ($interval_time == "5" || $interval_time == "15") {
                    if ($decimal_part != 3) {
                        $minutes = isset($decimal_part) ? (int) $decimal_part * 1 : 0; // Multiply by 1 to convert to minutes
                    } else {
                        $minutes = isset($decimal_part) ? (int) $decimal_part * 10 : 0; // Multiply by 10 to convert to minutes
                    }
                } else {
                    $minutes = isset($decimal_part) ? (int) $decimal_part * 1 : 0; // Multiply by 1 to convert to minutes
                }
            }

        } else {
            $hours = 0;
            $minutes = 0;
        }
    } else {
        $hours = 0;
        $minutes = 0;
    }
    // Format hours and minutes
    $return_time_formatted = sprintf('%02d:%02d', $hours, $minutes);
    
    
    // Combine date and time if both are available
    $return_date_time = $return_date ? gmdate("Y-m-d", strtotime($return_date)) : "";
    if ($return_date_time && $return_time !== "") {
        $return_date_time .= " " . $return_time_formatted;
    }

    
}
if (MP_Global_Function::get_settings("mptbm_general_settings", "enable_filter_via_features") == "yes") {
    $feature_passenger_number = isset($_POST["feature_passenger_number"]) ? sanitize_text_field($_POST["feature_passenger_number"]) : "";
    $feature_bag_number = isset($_POST["feature_bag_number"]) ? sanitize_text_field($_POST["feature_bag_number"]) : "";
    $feature_hand_luggage_number = isset($_POST["feature_hand_luggage_number"]) ? sanitize_text_field($_POST["feature_hand_luggage_number"]) : "";
}
// Upper bound of the "Number Of Passengers"/"Number Of Bags" filter dropdowns:
// the largest capacity anywhere in the fleet, so every vehicle stays reachable.
// Read as plain ints - get_feature_bag()/get_feature_passenger() pass $single =
// 0 to get_post_meta(), so each one hands back an *array*, and max() over an
// array of arrays compared them element-wise. That happened to give the right
// answer, but it broke in two ways: max([]) is a fatal ValueError in PHP 8 when
// no vehicle exists yet, and a vehicle with the meta missing contributes an
// empty array that can win the comparison, collapsing the dropdown to just "0".
$mptbm_bags = 0;
$mptbm_passengers = 0;
$mptbm_hand_luggage_max = 0;
$mptbm_all_transport_id = MP_Global_Function::get_all_post_id('mptbm_rent');
foreach ($mptbm_all_transport_id as $key => $value) {
	$mptbm_bags = max($mptbm_bags, (int) get_post_meta($value, 'mptbm_maximum_bag', true));
	$mptbm_passengers = max($mptbm_passengers, (int) get_post_meta($value, 'mptbm_maximum_passenger', true));
	$mptbm_hand_luggage_max = max($mptbm_hand_luggage_max, (int) get_post_meta($value, 'mptbm_maximum_hand_luggage', true));
}

$selected_max_passenger = isset($_POST['mptbm_max_passenger']) ? intval($_POST['mptbm_max_passenger']) : 0;
$selected_max_bag = isset($_POST['mptbm_max_bag']) ? intval($_POST['mptbm_max_bag']) : 0;
$selected_max_hand_luggage = isset($_POST['mptbm_max_hand_luggage']) ? intval($_POST['mptbm_max_hand_luggage']) : 0;


// Values to show in summary box (prefer user selections from form)
$summary_passenger = $selected_max_passenger ?: (isset($_POST['mptbm_passengers']) ? absint($_POST['mptbm_passengers']) : '');
$summary_bag = $selected_max_bag ?: '';
$summary_hand_luggage = $selected_max_hand_luggage ?: '';


// Prefer the server-verified distance/duration already calculated by the caller
// (Frontend/MPTBM_Transport_Search.php::get_mptbm_map_search_result(), which sets
// $distance/$duration from get_server_distance_with_stops() before including this
// template). Only fall back to the client-side POST/cookie estimate when the
// server-side value isn't available, so the price shown here always matches what
// add_cart_item_data() charges at checkout (same session distance, same number).
if (empty($distance)) {
    $distance = isset($_POST['mptbm_distance']) && !empty($_POST['mptbm_distance']) ? absint($_POST['mptbm_distance']) : (isset($_COOKIE['mptbm_distance']) ? absint($_COOKIE['mptbm_distance']) : '');
}
if (empty($duration)) {
    $duration = isset($_POST['mptbm_duration']) && !empty($_POST['mptbm_duration']) ? absint($_POST['mptbm_duration']) : (isset($_COOKIE['mptbm_duration']) ? absint($_COOKIE['mptbm_duration']) : '');
}


// Fallback values for object caching compatibility
if (empty($distance)) {
    $distance = 1000; // Default 1km in meters
}
if (empty($duration)) {
    $duration = 3600; // Default 1 hour in seconds
}

// The distance/duration every price below was calculated from, pre-formatted for
// display. The map's own Total Distance/Total Time bar is written by the browser's
// Directions call, which is a different lookup than the server-side one used for
// pricing and can legitimately disagree with it (different provider, different
// route). Publishing the priced numbers here lets mptbm_reveal_inline_results()
// put the same figures in the bar once results render, so the customer is never
// shown one distance while being quoted a fare for another. Rendered as classes,
// not names, so they stay out of the posted payload and can't collide with the
// mptbm_hidden_* fields the map script maintains separately.
$mptbm_search_context = MPTBM_Function::get_search_context();
$mptbm_priced_distance_text = !empty($mptbm_search_context['distance_verified']) ? MPTBM_Function::format_distance_text($distance) : '';
$mptbm_priced_duration_text = !empty($mptbm_search_context['distance_verified']) ? MPTBM_Function::format_duration_text($duration) : '';
?>
<div data-tabs-next="#mptbm_search_result" class="mptbm_map_search_result">
	<input type="hidden" name="mptbm_post_id" value="" data-price="" />
	<input type="hidden" name="mptbm_start_place" value="<?php echo esc_attr($start_place); ?>" />
	<input type="hidden" name="mptbm_end_place" value="<?php echo esc_attr($end_place); ?>" />
	<input type="hidden" name="mptbm_start_place_coordinates" value="<?php echo esc_attr(is_array($start_place_coordinates) ? json_encode($start_place_coordinates) : $start_place_coordinates); ?>" />
	<input type="hidden" name="mptbm_end_place_coordinates" value="<?php echo esc_attr(is_array($end_place_coordinates) ? json_encode($end_place_coordinates) : $end_place_coordinates); ?>" />
	<?php foreach ($extra_stop_places as $mptbm_stop_display) : ?>
	<input type="hidden" name="mptbm_extra_stop_place[]" class="mptbm_hidden_extra_stop_place" value="<?php echo esc_attr($mptbm_stop_display); ?>" />
	<?php endforeach; ?>
	<input type="hidden" name="mptbm_date" value="<?php echo esc_attr($date); ?>" />
	<input type="hidden" name="mptbm_time" value="<?php echo esc_attr($start_time); ?>"/>
	<?php // SECURITY: fresh add-to-cart nonce, regenerated on every server-side search response. ?>
	<?php wp_nonce_field('mptbm_add_to_cart', 'mptbm_add_to_cart_nonce', false); ?>
    <input type="hidden" name="mptbm_hidden_distance" value="<?php echo esc_attr($distance); ?>" />
    <input type="hidden" name="mptbm_hidden_duration" value="<?php echo esc_attr($duration); ?>" />
    <input type="hidden" name="mptbm_hidden_duration_text" value="" />
    <input type="hidden" class="mptbm_priced_distance_text" value="<?php echo esc_attr($mptbm_priced_distance_text); ?>" />
    <input type="hidden" class="mptbm_priced_duration_text" value="<?php echo esc_attr($mptbm_priced_duration_text); ?>" />
	<input type="hidden" name="mptbm_taxi_return" value="<?php echo esc_attr($two_way); ?>" />
	<input type="hidden" name="mptbm_waiting_time" value="<?php echo esc_attr($waiting_time); ?>" />
	<input type="hidden" name="mptbm_fixed_hours" value="<?php echo esc_attr($fixed_time); ?>" />
	<input type="hidden" name="mptbm_max_passenger" value="<?php echo esc_attr($selected_max_passenger); ?>"/>
	<input type="hidden" name="mptbm_max_bag" value="<?php echo esc_attr($selected_max_bag); ?>"/>
	<input type="hidden" name="mptbm_max_hand_luggage" value="<?php echo esc_attr($selected_max_hand_luggage); ?>"/>
	<input type="hidden" name="mptbm_child_seats" value="<?php echo esc_attr(isset($_POST['mptbm_child_seats']) ? absint($_POST['mptbm_child_seats']) : 0); ?>"/>
	<input type="hidden" name="mptbm_flight_number" value="<?php echo esc_attr(isset($_POST['mptbm_flight_number']) ? sanitize_text_field(wp_unslash($_POST['mptbm_flight_number'])) : ''); ?>"/>
	<input type="hidden" name="mptbm_airport_terminal" value="<?php echo esc_attr(isset($_POST['mptbm_airport_terminal']) ? sanitize_text_field(wp_unslash($_POST['mptbm_airport_terminal'])) : ''); ?>"/>
	<input type="hidden" name="mptbm_nameboard_text" value="<?php echo esc_attr(isset($_POST['mptbm_nameboard_text']) ? sanitize_text_field(wp_unslash($_POST['mptbm_nameboard_text'])) : ''); ?>"/>
	<input type="hidden" name="mptbm_lead_passenger_name" value="<?php echo esc_attr(isset($_POST['mptbm_lead_passenger_name']) ? sanitize_text_field(wp_unslash($_POST['mptbm_lead_passenger_name'])) : ''); ?>"/>
	<input type="hidden" name="mptbm_lead_passenger_phone" value="<?php echo esc_attr(isset($_POST['mptbm_lead_passenger_phone']) ? sanitize_text_field(wp_unslash($_POST['mptbm_lead_passenger_phone'])) : ''); ?>"/>
	<input type="hidden" name="mptbm_original_price_base" value="<?php echo esc_attr($mptbm_original_price_base); ?>" />
	<?php if ($two_way > 1 && MP_Global_Function::get_settings("mptbm_general_settings", "enable_return_in_different_date") == "yes") { ?>
				<input type="hidden" name="mptbm_map_return_date" id="mptbm_map_return_date" value="<?php echo esc_attr($return_date); ?>" />
				<input type="hidden" name="mptbm_map_return_time" id="mptbm_map_return_time" value="<?php echo esc_attr($return_time); ?>" />

			<?php
} ?>
	<input type="hidden" name="mptbm_waiting_time" value="<?php echo esc_attr($waiting_time); ?>" />
	<input type="hidden" name="mptbm_fixed_hours" value="<?php echo esc_attr($fixed_time); ?>" />
	<?php 
	// Pass selected filter values to next page
	$pro_active = class_exists('MPTBM_Dependencies_Pro');
	$search_filter_settings = $pro_active ? get_option('mptbm_search_filter_settings', array()) : array();
	$enable_max_passenger_filter = isset($search_filter_settings['enable_max_passenger_filter']) ? $search_filter_settings['enable_max_passenger_filter'] : 'no';
	$enable_max_bag_filter = isset($search_filter_settings['enable_max_bag_filter']) ? $search_filter_settings['enable_max_bag_filter'] : 'no';
	$enable_max_hand_luggage_filter = isset($search_filter_settings['enable_max_hand_luggage_filter']) ? $search_filter_settings['enable_max_hand_luggage_filter'] : 'no';
	
	if ($pro_active && $enable_max_passenger_filter === 'yes') {
		$selected_passenger = isset($_POST['mptbm_max_passenger']) ? absint($_POST['mptbm_max_passenger']) : '';
		if ($selected_passenger) {
			echo '<input type="hidden" name="mptbm_max_passenger" value="' . esc_attr($selected_passenger) . '" />';
		}
	}
	
	if ($pro_active && $enable_max_bag_filter === 'yes') {
		$selected_bag = isset($_POST['mptbm_max_bag']) ? absint($_POST['mptbm_max_bag']) : '';
		if ($selected_bag !== '') {
			echo '<input type="hidden" name="mptbm_max_bag" value="' . esc_attr($selected_bag) . '" />';
		}
	}
	
	if ($pro_active && $enable_max_hand_luggage_filter === 'yes') {
		$selected_hand_luggage = isset($_POST['mptbm_max_hand_luggage']) ? absint($_POST['mptbm_max_hand_luggage']) : '';
		if ($selected_hand_luggage !== '') {
			echo '<input type="hidden" name="mptbm_max_hand_luggage" value="' . esc_attr($selected_hand_luggage) . '" />';
		}
	}
	?>
	<div class="mp_sticky_section">
		<div class="flexWrap">
            
			<?php include MPTBM_Function::template_path("registration/summary.php"); ?>
			<div class="mainSection ">
				<div class="mp_sticky_depend_area mptbm_view_list">
				<!-- Filter area start -->
				<?php if (MP_Global_Function::get_settings("mptbm_general_settings", "enable_filter_via_features") == "yes") { ?>
				<div class="_dLayout_dFlex_fdColumn_btLight_2 mptbm-filter-feature">
					<div class="mptbm-filter-feature-input">
						<span><i class="fas fa-users _textTheme_mR_xs"></i><?php esc_html_e("Number Of Passengers", "ecab-taxi-booking-manager"); ?></span>
                        <label>
								<select id ="mptbm_passenger_number" class="formControl" name="mptbm_passenger_number">
								<?php
                                    for ($i = 0; $i <= $mptbm_passengers; $i++) {
                                        echo '<option value="' . esc_html($i) . '">' .  esc_html($i) . '</option>';
                                    }
                                ?>
								</select>
								
							</label>
						</div>
						<div class="mptbm-filter-feature-input">
						<span><i class="fa  fa-shopping-bag _textTheme_mR_xs"></i><?php esc_html_e("Number Of Bags", "ecab-taxi-booking-manager"); ?></span>
                        <label>
								<select id ="mptbm_shopping_number" class="formControl" name="mptbm_shopping_number">
                                    <?php
                                        for ($i = 0; $i <= $mptbm_bags; $i++) {
                                            echo '<option value="' . esc_html($i) . '">' .  esc_html($i) . '</option>';
                                        }
                                    ?>
								</select>
							</label>
						</div>
						
					</div>
				<?php
} ?>
				<!-- Filter area end -->
					<?php
					// Resolve human-readable pickup/dropoff for the trip summary bar - same
					// taxonomy-resolution rules summary.php uses, so this never shows a raw
					// slug/term id for manual or fixed-zone bookings.
					$toolbar_start_display = $start_place;
					if ($price_based == 'manual') {
						$toolbar_start_display = MPTBM_Function::get_taxonomy_name_by_slug($start_place, 'locations');
					} elseif ($price_based == 'fixed_zone' && strpos($start_place, 'term_') === 0) {
						$toolbar_term = get_term(absint(str_replace('term_', '', $start_place)), 'locations');
						if ($toolbar_term && !is_wp_error($toolbar_term)) {
							$toolbar_start_display = $toolbar_term->name;
						}
					}
					$toolbar_end_display = $end_place;
					if ($price_based == 'manual') {
						$toolbar_end_display = MPTBM_Function::get_taxonomy_name_by_slug($end_place, 'locations');
					} elseif (($price_based == 'fixed_zone' || $price_based == 'fixed_zone_dropoff') && strpos($end_place, 'term_') === 0) {
						$toolbar_term = get_term(absint(str_replace('term_', '', $end_place)), 'locations');
						if ($toolbar_term && !is_wp_error($toolbar_term)) {
							$toolbar_end_display = $toolbar_term->name;
						}
					}
					$toolbar_show_dropoff = !($price_based == 'fixed_hourly' && $disable_dropoff_hourly === 'disable');
					$toolbar_show_passengers = ($pro_active && $enable_max_passenger_filter === 'yes' && $selected_max_passenger);
					// The toolbar has room for the place name only, not the full "City, Region,
					// Country" string the map autocomplete stores - take just the first segment.
					$toolbar_place_short = function ($place) {
						// get_taxonomy_name_by_slug() returns null for a slug with no matching
						// location term; explode() deprecates null on PHP 8.1+.
						$parts = explode(',', (string) $place);
						return trim($parts[0]);
					};
					$toolbar_start_display = $toolbar_place_short($toolbar_start_display);
					$toolbar_end_display = $toolbar_place_short($toolbar_end_display);
					// Order the results list is presented in before the customer touches the
					// "Sort by" control. Free always answers 'recommended' (the query order,
					// i.e. exactly what this list has always done); add-ons can return any of
					// the values the dropdown below offers, and the cards are then printed in
					// that order server-side rather than being shuffled by JS after paint.
					$mptbm_default_sort = apply_filters('mptbm_default_sort_order', 'recommended');
					?>
					<div class="mptbm_results_toolbar">
						<div class="mptbm_results_trip">
							<span class="mptbm_results_trip_place">
								<i class="fas fa-map-marker-alt mptbm_results_pin_start"></i>
								<span class="mptbm_results_trip_place_text"><?php echo esc_html($toolbar_start_display); ?></span>
							</span>
							<?php if ($toolbar_show_dropoff && $toolbar_end_display) : ?>
							<span class="mptbm_results_trip_dots" aria-hidden="true"><span class="mptbm_results_trip_dots_pulse"></span></span>
							<span class="mptbm_results_trip_place">
								<i class="fas fa-map-marker-alt mptbm_results_pin_end"></i>
								<span class="mptbm_results_trip_place_text"><?php echo esc_html($toolbar_end_display); ?></span>
							</span>
							<?php endif; ?>
							<?php if ($toolbar_show_passengers) : ?>
							<span class="mptbm_results_trip_divider"></span>
							<span class="mptbm_results_trip_meta">
								<i class="fas fa-users"></i>
								<?php echo esc_html($selected_max_passenger); ?> <?php esc_html_e('passengers', 'ecab-taxi-booking-manager'); ?>
							</span>
							<?php endif; ?>
						</div>
						<?php if ($date) : ?>
						<div class="mptbm_results_toolbar_middle">
							<div class="mptbm_summary_top_row">
								<?php if ($fixed_time && $fixed_time > 0) : ?>
								<div class="mptbm_summary_top_col mptbm_summary_col_duration">
									<h6 class="_mB_xs"><?php echo mptbm_get_translation('service_times_label', __('Duration', 'ecab-taxi-booking-manager')); ?></h6>
									<p class="_textLight_1"><?php echo esc_html($fixed_time); ?>&nbsp;<?php echo mptbm_get_translation('hours_in_waiting_label', __('Hours', 'ecab-taxi-booking-manager')); ?></p>
								</div>
								<?php endif; ?>
								<div class="mptbm_summary_top_col mptbm_summary_col_date">
									<h6 class="_mB_xs"><?php echo mptbm_get_translation('pickup_date_label', __('Pickup Date', 'ecab-taxi-booking-manager')); ?></h6>
									<p class="_textLight_1"><?php echo esc_html(MP_Global_Function::date_format($date)); ?></p>
								</div>
								<div class="mptbm_summary_top_col mptbm_summary_col_time">
									<h6 class="_mB_xs"><?php echo mptbm_get_translation('pickup_time_label', __('Pickup Time', 'ecab-taxi-booking-manager')); ?></h6>
									<p class="_textLight_1"><?php echo esc_html(MP_Global_Function::date_format($date, 'time')); ?></p>
								</div>
							</div>
						</div>
						<?php endif; ?>
					</div>
					<div class="mptbm_results_separator" aria-hidden="true"></div>
					<div class="mptbm_results_controls_row">
						<h3 class="mptbm_results_summary_title">
							<strong class="mptbm_results_count_number">0</strong> <?php esc_html_e('available', 'ecab-taxi-booking-manager'); ?>
						</h3>
						<?php if (MP_Global_Function::get_settings('mptbm_general_settings', 'hide_sort_view_controls', 'no') !== 'yes') { ?>
						<div class="mptbm_results_controls_right">
							<div class="mptbm_results_view_toggle" role="group" aria-label="<?php esc_attr_e('Layout view', 'ecab-taxi-booking-manager'); ?>">
								<button type="button" class="is-active" data-view="list" aria-label="<?php esc_attr_e('List view', 'ecab-taxi-booking-manager'); ?>">
									<i class="fas fa-list"></i>
								</button>
								<button type="button" data-view="grid" aria-label="<?php esc_attr_e('Grid view', 'ecab-taxi-booking-manager'); ?>">
									<i class="fas fa-th-large"></i>
								</button>
							</div>
							<label class="mptbm_results_sort">
								<span class="mptbm_results_sort_label_sr"><?php esc_html_e('Sort by', 'ecab-taxi-booking-manager'); ?></span>
								<select class="mptbm_sort_select formControl" aria-label="<?php esc_attr_e('Sort by', 'ecab-taxi-booking-manager'); ?>">
									<option value="recommended" <?php selected($mptbm_default_sort, 'recommended'); ?>><?php esc_html_e('Recommended', 'ecab-taxi-booking-manager'); ?></option>
									<option value="price_low" <?php selected($mptbm_default_sort, 'price_low'); ?>><?php esc_html_e('Price: Low to High', 'ecab-taxi-booking-manager'); ?></option>
									<option value="price_high" <?php selected($mptbm_default_sort, 'price_high'); ?>><?php esc_html_e('Price: High to Low', 'ecab-taxi-booking-manager'); ?></option>
									<option value="rating" <?php selected($mptbm_default_sort, 'rating'); ?>><?php esc_html_e('Highest Rated', 'ecab-taxi-booking-manager'); ?></option>
								</select>
							</label>
						</div>
						<?php } ?>
					</div>
					<?php

$source_vehicle_id = isset($_POST['mptbm_source_vehicle_id']) ? absint($_POST['mptbm_source_vehicle_id']) : 0;
$all_posts = MPTBM_Query::query_transport_list($price_based, $source_vehicle_id);

 
if ($all_posts->found_posts > 0) {
    $posts = $all_posts->posts;
    $vehicle_item_count = 0;

    // Each card is rendered into this list instead of straight to the page, so the
    // whole set can be ordered once every price is known and only then printed.
    // Prices cannot be compared any earlier than this: they are worked out inside
    // the loop below, per vehicle, from the searched route.
    $mptbm_result_items = [];
    
    
    foreach ($posts as $post) {
        $post_id = $post->ID;

        // Quantity/interval availability (Inventory Management > Booking Interval Time) always
        // applies, regardless of the check mode.
        // When Inventory Management is OFF for a vehicle, it still has exactly one physical
        // unit, so treat its quantity as 1 to prevent the same slot being double-booked.
        $mptbm_unavailable = false;
        $mptbm_unavailable_reason = '';

        $mptbm_enable_inventory_check = get_post_meta($post_id, 'mptbm_enable_inventory', true);
        $mptbm_force_single_quantity = ($mptbm_enable_inventory_check !== 'yes');
		$mptbm_fixed_time_unit_seconds = ($price_based === 'fixed_daily') ? DAY_IN_SECONDS : HOUR_IN_SECONDS;
		$mptbm_trip_duration = max(absint($duration ?? 0), (int) round((float) ($fixed_time ?? 0) * $mptbm_fixed_time_unit_seconds));
		if (MPTBM_Function::get_available_quantity($post_id, $start_date, $start_time_formatted, $mptbm_force_single_quantity, $mptbm_trip_duration, $return_date_time ?? '') <= 0) {
            $mptbm_unavailable = true;
            $mptbm_unavailable_reason = esc_html__('Fully booked for this time', 'ecab-taxi-booking-manager');
        }

        // Availability Check Mode: in Manual mode, the Vehicle Availability toggle is an
        // additional gate on top of the quantity check above. In Automatic mode, the toggle
        // is ignored entirely and only the quantity/interval check above applies.
        $availability_check_mode = get_post_meta($post_id, 'mptbm_availability_check_mode', true) ?: 'automatic';
        $mptbm_manually_marked_unavailable = ($availability_check_mode === 'manual' && get_post_meta($post_id, 'mptbm_availability_status', true) === 'unavailable');
        if ($mptbm_manually_marked_unavailable) {
            $mptbm_unavailable = true;
            $mptbm_unavailable_reason = MPTBM_Function::get_availability_reason_text($post_id);
        }

        // Only show an "Unavailable" badge with reason in the results when Inventory Management
        // is ON AND the vehicle has explicitly been marked Unavailable via Manual Availability
        // Check Mode. Any other cause of unavailability (e.g. quantity fully booked, or manual
        // mode not set to Unavailable) hides the vehicle from the search results entirely.
        $mptbm_show_unavailable_with_reason = ($mptbm_enable_inventory_check === 'yes' && $mptbm_manually_marked_unavailable);
        if ($mptbm_unavailable && !$mptbm_show_unavailable_with_reason) {
            continue; // Fully booked/unavailable - skip this vehicle from the results
        }

        $taxi_max_passenger = (int) get_post_meta($post_id, 'mptbm_maximum_passenger', true);
        $taxi_max_bag = (int) get_post_meta($post_id, 'mptbm_maximum_bag', true);
        $taxi_max_hand_luggage = (int) get_post_meta($post_id, 'mptbm_maximum_hand_luggage', true);
        
        
        if (
            ($selected_max_passenger && $taxi_max_passenger < $selected_max_passenger) ||
            ($selected_max_bag && $taxi_max_bag < $selected_max_bag) ||
            ($selected_max_hand_luggage && $taxi_max_hand_luggage < $selected_max_hand_luggage)
        ) {
            continue; // Skip this taxi, it doesn't meet the filter
        }
        
        $check_schedule = wptbm_get_schedule($post_id, $days_name, $start_date,$start_time_schedule, $return_time_schedule, $start_place_coordinates, $end_place_coordinates, $price_based);
        
        if ($check_schedule) {
            // Check location_exit for manual/fixed_zone/fixed_zone_dropoff pricing modes
            $location_exit = MPTBM_Function::location_exit($post_id, $start_place, $end_place, $geo_fence_coords);
            
            if (!$location_exit) {
                continue;
            }
            
            $vehicle_item_count = $vehicle_item_count + 1;
            $price_display_type = MP_Global_Function::get_post_info($post_id, 'mptbm_price_display_type', 'normal');
            $custom_message = MP_Global_Function::get_post_info($post_id, 'mptbm_custom_price_message', '');
            
            
            // Get the price (pass geo_fence_coords for fixed_zone/fixed_zone_dropoff geo-fence
            // validation, and the posted pickup/dropoff coordinates directly for fixed_distance/
            // fixed_map's Location-to-Location & Area-to-Location matching - so that matching
            // doesn't depend on the session-stored search context being readable on this host)
            $price = MPTBM_Function::get_price($post_id, $distance, $duration, $start_place, $end_place, $waiting_time, $two_way, $fixed_time, $geo_fence_coords, MPTBM_Function::normalize_coordinates($start_place_coordinates), MPTBM_Function::normalize_coordinates($end_place_coordinates));
            
            
            // Calculate Base Price server-side for list display. This is the same calculation
            // add-to-cart and every checkout re-run, so the listed fare and the charged fare
            // cannot drift apart (a separate copy here once charged the per-mile rate for every
            // kilometre, and then left out the return leg's own base run).
            $base_price_extra = 0;
            $price_based_mode = isset($_POST['price_based']) ? sanitize_text_field($_POST['price_based']) : 'dynamic';
            $fixed_route_found = MPTBM_Function::fixed_route_found($post_id);

            if ($price_based_mode !== 'fixed_map' || !$fixed_route_found) {
                $base_price_extra = MPTBM_Function::calculate_base_location_price($post_id, array(
                    'start_coords' => MPTBM_Function::normalize_coordinates($start_place_coordinates),
                    'end_coords'   => MPTBM_Function::normalize_coordinates($end_place_coordinates),
                    'two_way'      => $two_way,
                ));
            }
            
            // Calculate Tax Multiplier for this transport
            $tax_multiplier = 1;
            // Only apply multiplier if prices are entered exclusive but displayed inclusive
            if ( function_exists('wc_tax_enabled') && wc_tax_enabled() && !wc_prices_include_tax() && get_option( 'woocommerce_tax_display_shop' ) === 'incl' ) {
                $_prod_id = MP_Global_Function::get_post_info($post->ID, 'link_wc_product', $post->ID);
                $prod = wc_get_product($_prod_id);
                if ($prod && $prod->is_taxable()) {
                    $tax_rates = WC_Tax::get_rates($prod->get_tax_class());
                    $sample_price = 100;
                    $taxes = WC_Tax::calc_tax($sample_price, $tax_rates, false);
                    $tax_multiplier = ($sample_price + array_sum($taxes)) / $sample_price;
                }
            }

            // Flat charge per extra stop the customer added between pickup and drop-off (matches
            // the same calculation applied at add-to-cart time in MPTBM_Woocommerce.php).
            $stop_price_per_unit = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_stop_price', 0);
            $stop_total_price = $stop_price_per_unit * count($extra_stop_places);

            // Airport surcharge (doubled for return journeys) so the customer sees it before clicking Book Now.
            $airport_surcharge_fee = 0.0;
            if (method_exists('MPTBM_Function', 'calculate_surcharges')) {
                $search_surcharges = MPTBM_Function::calculate_surcharges($post_id, array(
                    'start_place'  => $start_place,
                    'end_place'    => $end_place,
                    'start_coords' => MPTBM_Function::normalize_coordinates($start_place_coordinates),
                    'end_coords'   => MPTBM_Function::normalize_coordinates($end_place_coordinates),
                    'two_way'      => $two_way,
                ));
                $airport_surcharge_fee = (float) ($search_surcharges['airport_fee'] ?? 0.0);
            }

            $display_price = $price + ($base_price_extra * $tax_multiplier) + $stop_total_price + $airport_surcharge_fee;


            // Only skip display if price is 0 and we're not in zero or custom message mode. A card
            // whose own fare is not a real price is skipped too: checkout refuses to book it
            // (MPTBM_Function::validate_transport_price()), even when base or stop charges add up.
            if ($price_display_type === 'normal' && (!$display_price || is_wp_error(MPTBM_Function::validate_transport_price($post_id, $price)))) {
                continue;
            }
            
            // Handle price display
            if ($price_display_type === 'custom_message' && $custom_message) {
                $price_display = '<div class="mptbm-custom-price-message" style="font-size: 15px;">' . wp_kses_post($custom_message) . '</div>';
                $raw_price = 0; // Set raw price to 0 for custom message
                // No comparable figure is shown on this card, so it must stay out of
                // price ordering and out of "cheapest vehicle" entirely - same reason
                // $raw_price is zeroed just above.
                $display_price = 0;
            } else {
                $wc_price = MP_Global_Function::wc_price($post_id, $display_price);
                // Use high-precision price for calculation to match backend, but ensure it receives same tax treatment if needed
                $raw_price = $price; 
                // Note: If tax_multiplier > 1.0, and we want frontend to sum inclusive prices, we might need to adjust this.
                // But for now, we rely on the fact that get_price is raw. 
                // If tax_multiplier is 1, this is perfect. 
                // If tax_multiplier > 1, frontend JS sums (transport + base) then formatting might be tricky? 
                // Actually JS uses data-tax-multiplier to adjust base price. 
                // Wait, JS uses raw transport + (raw base * tax).
                // If transport also needs tax, JS isn't doing it currently (we reverted that).
                // But since tax_multiplier logic in choose_vehicles lines 1045-1054 handles checks,
                // let's stick to passing the raw price and letting nature take its course.
                
                // Correction: formatting is done by mp_price_format using the computed sum.
                $price_display = $wc_price;
            }
            
            // Reset before the include so the rating read back below can only ever be
            // this vehicle's own - the template leaves it untouched on the paths where
            // it renders nothing at all.
            $vehicle_avg_rating = 0;
            ob_start();
            include MPTBM_Function::template_path("registration/vehicle_item.php");
            $mptbm_item_html = ob_get_clean();

            if (trim($mptbm_item_html) !== '') {
                $mptbm_result_items[] = array(
                    'post_id' => $post_id,
                    // The figure actually printed on the card, which is not always
                    // $raw_price: base-price and per-stop charges are added on top of it
                    // for display. Ordering on anything else would put the list in a
                    // different order than the prices the customer is reading.
                    'price'   => (float) $display_price,
                    'rating'  => (float) $vehicle_avg_rating,
                    'html'    => $mptbm_item_html,
                    // Structured copy of what the card shows, for the mobile app API.
                    'fare'    => array(
                        'transport'          => (float) $price,
                        'base_location'      => (float) ($base_price_extra * $tax_multiplier),
                        'stops'              => (float) $stop_total_price,
                        'display_type'       => $price_display_type,
                        'custom_message'     => (string) $custom_message,
                        'unavailable'        => (bool) $mptbm_unavailable,
                        'unavailable_reason' => (string) $mptbm_unavailable_reason,
                    ),
                );
            }
        }
    }

    /**
     * Order of the rendered vehicle cards. Free returns them untouched, in query
     * order. Each entry has 'post_id', 'price' (as displayed), 'rating' and 'html';
     * a handler should reorder the list and return it, not rewrite the markup.
     */
    $mptbm_result_items = apply_filters('mptbm_search_result_items', $mptbm_result_items, array(
        'default_sort' => $mptbm_default_sort,
        'price_based'  => $price_based,
    ));

    foreach ((array) $mptbm_result_items as $mptbm_result_item) {
        if (is_array($mptbm_result_item) && isset($mptbm_result_item['html'])) {
            echo $mptbm_result_item['html']; // Already-escaped markup built by vehicle_item.php.
        }
    }

} else {
?>
						<div class="_dLayout_mT_bgWarning">
							<h3><?php esc_html_e("No Transport Available !", "ecab-taxi-booking-manager"); ?></h3>
						</div>
					<?php
}
?>
					<script>
						jQuery(document).ready(function () {
							var allHidden = true;
							jQuery(".mptbm_booking_item").each(function() {
								if (!jQuery(this).hasClass("mptbm_booking_item_hidden")) {
									allHidden = false;
									return false; // Exit the loop early if any item is not hidden
								}
							});

							// If all items have the hidden class, log them
							if (allHidden) {
								jQuery('.geo-fence-no-transport').show(300);
							}
						});
					</script>
					<div class="geo-fence-no-transport">
						<?php 
							$custom_message = MP_Global_Function::get_settings('mptbm_general_settings', 'no_transport_message', '<h3>' . esc_html__("No Transport Available !", "ecab-taxi-booking-manager") . '</h3>');
							echo wp_kses_post($custom_message);
						?>
					</div>
					<div class="mptbm_extra_service"></div>
				</div>
			</div>
		</div>
	</div>
</div>
<div data-tabs-next="#mptbm_order_summary" class="mptbm_order_summary">
	<div class="mp_sticky_section">
		<div class="flexWrap">
			<?php include MPTBM_Function::template_path("registration/summary.php"); ?>
			<div class="mainSection ">
				<div class="mp_sticky_depend_area fdColumn mptbm_checkout_area">
				</div>
			</div>
		</div>
	</div>
</div>
<?php

?>
