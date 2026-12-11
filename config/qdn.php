<?php

return [
    /*
     * Containment step (right after PE Validation).
     *
     * true (default): PE Validation / Create QDN (Customer: Others) send the
     * QDN to For Containment, and RCA can't start until Containment is
     * answered.
     *
     * false: Containment is skipped for every QDN. New QDNs go straight to
     * For Dept RCA, QDNs waiting at For Containment are moved on to For Dept
     * RCA, and RCA no longer needs Containment first. Set it back to true
     * to turn Containment on again (For Dept RCA QDNs that never had
     * Containment then go back to For Containment).
     *
     * .env: QDN_REQUIRE_CONTAINMENT=false, then php artisan config:clear
     */
    'require_containment' => env('QDN_REQUIRE_CONTAINMENT', false),
];
