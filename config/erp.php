<?php

return [
    /*
    | Show the "historical invoice" checkbox on purchase and sales invoices.
    | Turn on while entering old paper invoices after go-live, then turn off.
    */
    'historical_invoices' => (bool) env('ERP_HISTORICAL_INVOICES', false),
];
