<?php

return [

    /*
    | Staff always work in exactly one building: the one they picked in the switcher, else the first of the list (see IdentifyTenant).
    | Only the older tests switch this off, because their fixtures use several buildings at once; ActiveBuildingTest and the browser tests run with it on.
    */
    'require_active' => (bool) env('REQUIRE_ACTIVE_BUILDING', true),

    /*
    | The technical passport (ЗУЕС чл. 52–53): its page, its reminders and its document category. Hidden for now (2026-12-05: not expected
    | to be used); the code and any data stay, so it comes back by setting BUILDING_PASSPORT=true. PassportTest switches it on.
    */
    'passport' => (bool) env('BUILDING_PASSPORT', false),

];
