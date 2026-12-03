<?php

// Isolated, explicit LOCAL_POS_JAYA test lane. Production writer and readers
// remain on their existing gates; I15 intercompany is never enabled here.
return [
    'stock_hpp_enabled' => env('FINANCE_F15A_HF04_STOCK_HPP_ENABLED', false),
];
