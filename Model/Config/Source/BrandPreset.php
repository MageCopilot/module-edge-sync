<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * Option source model for Storefront base theme presets.
 */
class BrandPreset implements OptionSourceInterface
{
    /**
     * Return available storefront preset options.
     *
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'default', 'label' => __('MageCopilot Tech (Default)')],
            ['value' => 'nordic-outdoor', 'label' => __('Nordic Trail (Editorial Light)')],
            ['value' => 'apex-industrial', 'label' => __('Apex Industrial (B2B Portal)')],
        ];
    }
}
