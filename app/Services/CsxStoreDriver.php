<?php

namespace App\Services;

class CsxStoreDriver extends ResellerApiDriver
{
    protected string $prefix = '/api/v1';

    protected string $currency = 'USD';

    protected string $catalogKey = 'services';

    protected string $productIdField = 'service_id';

    protected string $purchaseIdField = 'service_id';

    protected string $priceField = 'price';

    protected string $deliveryField = 'products';

    protected string $amountField = 'total_cost';

    protected string $balanceField = 'wallet_balance';

    protected string $balanceEndpoint = 'me';

    protected string $referenceField = 'order_id';

    protected string $emailField = 'activation_email';
}
