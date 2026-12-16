<?php

namespace Pinelabs\PinePGGateway\Model\Config\Source;

class CheckoutProvider implements \Magento\Framework\Option\ArrayInterface
{
    public function toOptionArray()
    {
        return [
            ['value' => 'ipg', 'label' => __('IPG')],
            ['value' => 'fss', 'label' => __('Credit+ PO')],
        ];
    }
}