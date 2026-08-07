<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Daily Upload Limit
    |--------------------------------------------------------------------------
    |
    | The maximum number of images that may be uploaded across the whole
    | application per calendar day. Uploads beyond this limit receive a
    | 429 response until the next day.
    |
    */

    'daily_upload_limit' => env('IMAGES_DAILY_UPLOAD_LIMIT', 100_000),

];
