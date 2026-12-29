<?php

return [
    // Dispatch errors
    'no_order_to_dispatch' => 'سفارشی برای اعزام یافت نشد.',
    'no_order_config_for_dispatch' => 'پیکربندی سفارش برای اعزام یافت نشد.',
    'order_type_not_dispatchable' => 'سفارش‌های این نوع قابل اعزام نیستند.',
    'no_driver_assigned' => 'هیچ راننده‌ای برای اعزام سفارش تخصیص داده نشده است!',
    'already_dispatched' => 'سفارش قبلاً اعزام شده است!',
    'no_driver_assigned_to_dispatch' => 'هیچ راننده‌ای برای اعزام سفارش تخصیص داده نشده است.',
    'dispatch_order_first' => 'برای پیشنهاد سفارش به رانندگان، ابتدا سفارش را اعزام کنید.',

    // Order errors
    'not_found_for_route_update' => 'سفارشی برای به‌روزرسانی مسیر یافت نشد.',
    'unable_to_find_order' => 'امکان یافتن سفارش وجود ندارد.',
    'invalid_driver_selected' => 'راننده انتخاب‌شده برای تخصیص سفارش‌ها نامعتبر است.',
    'no_order_to_cancel' => 'سفارشی برای لغو یافت نشد.',
    'not_found' => 'سفارش یافت نشد.',
    'creation_failed' => 'هنگام ایجاد سفارش خطایی رخ داد.',
    'tracking_lookup_error' => 'سفارشی با شماره رهگیری واردشده یافت نشد.',
    'no_order_found' => 'سفارش یافت نشد.',
    'order_resource_not_found' => 'سفارش موردنظر یافت نشد.',
    'order_config_not_found' => 'پیکربندی سفارش یافت نشد.',
    'order_not_found_to_start' => 'سفارشی برای شروع یافت نشد.',
    'order_already_started' => 'سفارش قبلاً شروع شده است.',
    'order_already_started_or_ended' => 'این سفارش قبلاً شروع شده یا به پایان رسیده است.',
    'order_not_found_to_schedule' => 'سفارشی برای زمان‌بندی یافت نشد.',
    'unauthorized' => 'دسترسی غیرمجاز است.',

    // Driver and vehicle assignment
    'no_driver_assigned_to_order' => 'هیچ راننده‌ای به سفارش تخصیص داده نشده است.',
    'order_has_no_driver' => 'هیچ راننده‌ای به سفارش تخصیص داده نشده است.',
    'order_already_has_driver' => 'قبلاً یک راننده به این سفارش تخصیص داده شده است.',
    'driver_not_in_organization' => 'راننده انتخاب‌شده متعلق به سازمان شما نیست. یکی از رانندگان سازمان خود را انتخاب کنید.',
    'vehicle_not_in_organization' => 'خودروی انتخاب‌شده متعلق به سازمان شما نیست. یکی از خودروهای سازمان خود را انتخاب کنید.',
    'bulk_driver_assignment_queued' => 'درخواست تخصیص راننده (:driver) به :count سفارش در صف قرار گرفت.',

    // Driver offers
    'offered_to_drivers' => '{1} سفارش به :count راننده پیشنهاد شد.|[2,*] سفارش به :count راننده پیشنهاد شد.',
    'no_available_driver_in_range' => 'در محدودهٔ محل دریافت سفارش، هیچ رانندهٔ آنلاینی در دسترس نیست.',
    'order_cannot_be_reoffered' => 'فقط سفارشی که به رانندگان نزدیک پیشنهاد شده است، قابل پیشنهاد مجدد است.',
    'unable_to_reoffer_order' => 'امکان پیشنهاد مجدد سفارش وجود ندارد.',

    // Driver app
    'unable_to_ping_driver_app' => 'امکان ارسال درخواست بررسی اتصال به برنامه راننده وجود ندارد.',
    'driver_app_ping_sent' => 'درخواست بررسی اتصال به برنامه راننده ارسال شد.',

    // Route and waypoint errors
    'stop_cannot_be_updated' => 'در حال حاضر امکان به‌روزرسانی این توقف وجود ندارد.',
    'order_must_be_started' => 'پیش از به‌روزرسانی فعالیت نقطه مسیر، سفارش باید شروع شود.',
    'destination_change_not_allowed' => 'تغییر مقصد فقط برای سفارش‌های دارای چند نقطه مسیر امکان‌پذیر است.',
    'invalid_route_destination' => 'مکان انتخاب‌شده مقصد معتبری برای مسیر نیست.',

    // Order correction
    'correction_reason_required' => 'دلیل اصلاح سفارش را وارد کنید.',
    'invalid_correction_step' => 'امکان بازگرداندن سفارش به این مرحله وجود ندارد.',

    // Proof of delivery
    'unable_to_capture_photo' => 'امکان ثبت تصویر به‌عنوان مدرک وجود ندارد.',
    'no_photo_data' => 'داده‌ای برای ثبت تصویر وجود ندارد.',
    'verified_by_photo' => 'با عکس تأیید شد',
    'unable_to_retrieve_proof_of_delivery' => 'امکان دریافت مدرک تحویل برای مورد مشخص‌شده وجود ندارد.',

    // Import errors
    'invalid_file_type' => 'فایل بارگذاری‌شده نامعتبر است. نوع فایل باید یکی از موارد زیر باشد: :types',
    'invalid_import_file' => 'فایل نامعتبر است و امکان پردازش آن وجود ندارد.',

    // Label errors
    'unable_to_render_label' => 'امکان تولید برچسب وجود ندارد.',
    'unable_to_render_labels' => 'امکان تولید برچسب‌ها وجود ندارد.',
    'no_stop_labels' => 'توقف‌های این سفارش برچسب جداگانه ندارند.',
    'no_order_items' => 'این سفارش هیچ قلم کالایی ندارد.',
    'label_limit_exceeded' => 'تعداد برچسب‌ها بیش از :limit است. برچسب‌های هر توقف را جداگانه چاپ کنید.',

    // Success messages
    'bulk_canceled' => ':count سفارش لغو شد',
    'bulk_dispatched' => ':count سفارش اعزام شد',
    'canceled_successfully' => 'سفارش لغو شد',
    'dispatched_successfully' => 'سفارش اعزام شد',
    'scheduled_successfully' => 'سفارش زمان‌بندی شد',

    // Validation messages
    'invalid_order_config' => 'پیکربندی انتخاب‌شده سفارش نامعتبر است.',
    'invalid_photo_file' => 'فیلد :attribute باید یک فایل تصویر معتبر با حجم حداکثر ۱۰ مگابایت باشد.',
    'invalid_photo_data' => 'فیلد :attribute باید یک فایل تصویر یا رشتهٔ معتبر Base64 باشد.',
];
