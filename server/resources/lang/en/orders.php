<?php

return [
    // Dispatch errors
    'no_order_to_dispatch' => 'No order found to dispatch.',
    'no_order_config_for_dispatch' => 'No order config found for dispatch.',
    'order_type_not_dispatchable' => 'Orders of this type are not dispatched.',
    'no_driver_assigned' => 'No driver assigned to dispatch!',
    'already_dispatched' => 'Order has already been dispatched!',
    'no_driver_assigned_to_dispatch' => 'No driver assigned for order to dispatch to.',
    'dispatch_order_first' => 'Dispatch the order first to offer it to drivers.',

    // Order errors
    'not_found_for_route_update' => 'Unable to find order to update route for.',
    'unable_to_find_order' => 'Unable to find the order.',
    'invalid_driver_selected' => 'Invalid driver selected to assign orders to.',
    'no_order_to_cancel' => 'No order found to cancel.',
    'not_found' => 'Order not found.',
    'creation_failed' => 'Error occurred while trying to create an order',
    'tracking_lookup_error' => 'No order found using tracking number provided.',
    'no_order_found' => 'No order found.',
    'order_resource_not_found' => 'Order resource not found.',
    'order_config_not_found' => 'No order config found for order.',
    'order_not_found_to_start' => 'Unable to find order to start.',
    'order_already_started' => 'Order has already been started.',
    'order_already_started_or_ended' => 'This order has already started or ended.',
    'order_not_found_to_schedule' => 'No order found to schedule.',
    'unauthorized' => 'Unauthorized.',

    // Driver and vehicle assignment
    'no_driver_assigned_to_order' => 'No driver assigned to order.',
    'order_has_no_driver' => 'Order does not have an assigned driver.',
    'order_already_has_driver' => 'This order already has a driver.',
    'driver_not_in_organization' => 'The selected driver isn\'t in your organization. Choose one of your own drivers.',
    'vehicle_not_in_organization' => 'The selected vehicle isn\'t in your organization. Choose one of your own vehicles.',
    'bulk_driver_assignment_queued' => '{1} Queued assignment of driver (:driver) to :count order.|[0,*] Queued assignment of driver (:driver) to :count orders.',

    // Driver offers
    'offered_to_drivers' => '{1} Order offered to :count driver.|[2,*] Order offered to :count drivers.',
    'no_available_driver_in_range' => 'No available driver is online within range of the pickup.',
    'order_cannot_be_reoffered' => 'Only an order offered to nearby drivers can be offered again.',
    'unable_to_reoffer_order' => 'Unable to offer the order again.',

    // Driver app
    'unable_to_ping_driver_app' => 'Unable to ping driver app.',
    'driver_app_ping_sent' => 'Driver app ping sent.',

    // Route and waypoint errors
    'stop_cannot_be_updated' => 'That stop cannot be updated now.',
    'order_must_be_started' => 'Order must be started before waypoint activity can be updated.',
    'destination_change_not_allowed' => 'Destination can only be changed for multi-waypoint orders.',
    'invalid_route_destination' => 'Place resource is not a valid route destination.',

    // Order correction
    'correction_reason_required' => 'Say why the order is corrected.',
    'invalid_correction_step' => 'The order cannot be put back to that step.',

    // Proof of delivery
    'unable_to_capture_photo' => 'Unable to capture photo as proof.',
    'no_photo_data' => 'No photo data to capture.',
    'verified_by_photo' => 'Verified by Photo',
    'unable_to_retrieve_proof_of_delivery' => 'Unable to retrieve proof of delivery for subject.',

    // Import errors
    'invalid_file_type' => 'Invalid file uploaded, must be one of the following: :types',
    'invalid_import_file' => 'Unable to process the invalid file.',

    // Label errors
    'unable_to_render_label' => 'Unable to render label.',
    'unable_to_render_labels' => 'Unable to render labels.',
    'no_stop_labels' => 'The stops of this order have no labels of their own.',
    'no_order_items' => 'There are no items on this order.',
    'label_limit_exceeded' => 'That is more than :limit labels. Print them a stop at a time.',

    // Success messages
    'bulk_canceled' => '{1} Canceled :count order.|[0,*] Canceled :count orders.',
    'bulk_dispatched' => '{1} Dispatched :count order.|[0,*] Dispatched :count orders.',
    'canceled_successfully' => 'Order was canceled',
    'dispatched_successfully' => 'Order was dispatched',
    'scheduled_successfully' => 'Order scheduled',

    // Validation messages
    'invalid_order_config' => 'The selected order config is invalid.',
    'invalid_photo_file' => ':attribute must be a valid image file <= 10 MB.',
    'invalid_photo_data' => ':attribute must be an image file or a valid Base64 string.',
];
