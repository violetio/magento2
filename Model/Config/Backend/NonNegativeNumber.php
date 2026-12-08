<?php

namespace Violet\VioletConnect\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

/**
 * Accepts a blank value or a non-negative number written with a dot as the decimal separator.
 *
 * Used for the Price Override Guards. PriceGuard falls back to its default for anything that
 * is not numeric, so a value such as "0,5" or "1,000" would otherwise be saved and silently
 * ignored.
 */
class NonNegativeNumber extends Value
{
    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        $this->setValue($value);

        if ($value !== '' && (!is_numeric($value) || (float) $value < 0 || !is_finite((float) $value))) {
            throw new LocalizedException(__(
                '"%1" must be blank or a number of 0 or more, with a dot as the decimal separator (for example 0.5 or 1000).',
                (string) __($this->getFieldConfig('label') ?? $this->getPath())
            ));
        }

        return parent::beforeSave();
    }
}
