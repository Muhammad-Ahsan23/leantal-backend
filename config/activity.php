<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Activity log retention
    |--------------------------------------------------------------------------
    | Activity entries older than this many days are hidden from every API
    | response and deleted by the daily `activity:prune` command.
    | The note shown on the Activity pages must say the same number
    | (ACTIVITY_RETENTION_DAYS in src/utils/activityText.js on the frontend).
    */
    'retention_days' => 90,

];
