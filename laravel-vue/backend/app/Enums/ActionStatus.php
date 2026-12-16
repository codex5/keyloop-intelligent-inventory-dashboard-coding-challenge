<?php

namespace App\Enums;

/** Proposed actions a manager can log against an aging vehicle. */
enum ActionStatus: string
{
    case UnderReview = 'UNDER_REVIEW';
    case PriceReductionPlanned = 'PRICE_REDUCTION_PLANNED';
    case PromotionPlanned = 'PROMOTION_PLANNED';
    case TransferToBranch = 'TRANSFER_TO_BRANCH';
    case SendToAuction = 'SEND_TO_AUCTION';
    case Wholesale = 'WHOLESALE';
    case NoActionRequired = 'NO_ACTION_REQUIRED';
}
