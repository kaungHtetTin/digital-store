<?php

namespace App\Services;

class AitoolifyDriver extends ResellerApiDriver
{
    protected string $prefix = '/api/reseller/v1';

    protected string $currency = 'USDT';

    protected string $catalogKey = 'products';

    protected string $productIdField = 'id';

    protected string $purchaseIdField = 'product_id';

    protected string $priceField = 'your_cost';

    protected string $deliveryField = 'delivered';

    protected string $amountField = 'amount_charged';

    protected string $balanceField = 'balance';

    protected string $balanceEndpoint = 'balance';

    protected string $referenceField = 'order_ref';

    protected string $emailField = 'customer_email';
}
