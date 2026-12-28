<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * Option source model for Storefront hero layout variants.
 */
class HeroVariant implements OptionSourceInterface
{
    /**
     * Return available storefront hero layout variant options.
     *
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'tech_showcase', 'label' => __('Tech Showcase (Metrics and Flagship Card)')],
            ['value' => 'editorial_banner', 'label' => __('Editorial Banner (Commercial Campaign)')],
            ['value' => 'b2b_portal', 'label' => __('B2B Portal (SKU Lookup and Bulk Order)')],
        ];
    }
}
