<?php

namespace App\Enums;

/**
 * The store's answer to a product a customer asked for: not answered yet, we got it, we cannot get it.
 */
enum ProductRequestStatus: string
{
    case New = 'new';
    case Available = 'available';
    case Declined = 'declined';
}
