<?php

// Messages for the unified error codes (TD 3.1). Key = `code` in the error response.
return [
    'VALIDATION_FAILED' => 'The given data was invalid.',
    'UNAUTHENTICATED' => 'You must be signed in.',
    'FORBIDDEN' => 'You are not allowed to perform this action.',
    'NOT_FOUND' => 'The requested resource was not found.',
    'TOO_MANY_REQUESTS' => 'Too many requests. Please try again shortly.',
    'ACCOUNT_BLOCKED' => 'This account is blocked.',
    'TRADER_PENDING' => 'Your trader account is under review.',
    'LOGIN_THROTTLED' => 'Too many login attempts. Please try again shortly.',
    'PRODUCT_UNAVAILABLE' => 'This product is currently unavailable.',
    'ITEM_UNAVAILABLE' => 'An item is no longer available.',
    'OUT_OF_STOCK' => 'There is not enough stock for this order.',
    'PRICE_CHANGED' => 'Some prices have changed, please review your order',
    'COUPON_INVALID' => 'The coupon is not valid.',
    'GOVERNORATE_DISABLED' => 'Delivery is not available to this governorate.',
    'PAYMENT_METHOD_DISABLED' => 'This payment method is not available.',
    'RECEIPT_REQUIRED' => 'A payment receipt is required.',
    'METHOD_NOT_ALLOWED' => 'This HTTP method is not allowed.',
    'BAD_REQUEST' => 'The request is invalid.',
    'STATE_CONFLICT' => 'This action is not allowed in the current state.',
    'IN_USE' => 'This item cannot be deleted because it is in use.',
    'CONFIRMATION_REQUIRED' => 'This change needs confirmation.',
    'SERVER_ERROR' => 'An unexpected error occurred.',
    'EXCHANGE_RATE_REJECTED' => 'The new rate is too far from what is expected, so it was not applied.',
    'EXCHANGE_RATE_UNAVAILABLE' => 'The exchange rate could not be read now. Please try again later.',
];
