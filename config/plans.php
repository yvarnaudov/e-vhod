<?php

return [

    /*
    | еВход is free and open source: by default every organization gets every feature with no limits, whatever its plan.
    | Set EVERYTHING_FREE=false to enforce the plans (Безплатен / Платен) and the per-organization overrides from /app/admin
    | (App\Entitlements\Entitlements). The tests run with it off so the plan rules stay covered.
    */
    'everything_free' => (bool) env('EVERYTHING_FREE', true),

];
