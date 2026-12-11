<?php

namespace Rapidez\Paynl\Actions;

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use JustBetter\MagentoClient\Client\Magento;

class CheckSuccessfulOrder
{
    /**
     * @throws RequestException
     */
    public function __invoke(Request $request, Magento $magento)
    {
        $orderId = $request->get('id') ?: $request->get('orderId');
        $incrementId = $request->get('incrementId');
        if (empty($orderId) || empty($incrementId) || !preg_match('/^[a-zA-Z0-9]+X[a-zA-Z0-9]+$/', $orderId)) {
            return true;
        }

        $response = $magento
            ->store(config('rapidez.store_code'))
            ->graphql(
                view('paynl::graphql.get-transaction')->render(),
                [
                    'pay_order_id' => $orderId,
                    'order_number' => $incrementId
                ]
            )
            ->throw()
            ->object();

        // Both ids come from the url, so only act when the transaction belongs to the given order.
        if ((string) data_get($response, 'data.paynlGetTransaction.orderNumber') !== (string) $request->get('reference')) {
            return false;
        }

        if (!data_get($response, 'data.paynlGetTransaction.isSuccess', false)) {
            // https://github.com/paynl/magento2-graphql/blob/dcc3df5efceb43f6b8ec2c26833de7c52da0e564/Model/Resolver/RestoreCart.php#L66
            config('rapidez.models.sales_order')::query()
                ->where('increment_id', $incrementId)
                ->whereHas('sales_order_payments', fn($query) => $query
                    ->where('additional_information->transactionId', $orderId)
                )
                ->with([
                    'quote' => fn($query) => $query
                        ->withoutGlobalScopes()
                ])
                ->first()
                ?->quote
                ?->update(['is_active' => 1]);

            return false;
        }
        
        if (data_get($response, 'data.paynlGetTransaction.stateName', false) === 'PAID') {
            // Only trigger capture for paid transactions, this updates the Magento order even when Pay cannot reach the webhook.
            $magento
                ->store(config('rapidez.store_code'))
                ->graphql(
                    view('paynl::graphql.capture-transaction')->render(),
                    [
                        'pay_order_id' => $orderId,
                        'order_number' => $incrementId
                    ]
                );
        }

        return true;
    }
}
