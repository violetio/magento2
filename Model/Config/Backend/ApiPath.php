<?php

namespace Violet\VioletConnect\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

/**
 * Validates the violet/env/violet_apipath config value on save.
 *
 * Only blank (fall back to default) or an https:// URL pointing at violet.io
 * (including subdomains) is accepted. This prevents the admin API path from
 * being repointed at an attacker-controlled host where outbound requests —
 * which carry HMAC-signed payloads and, via the Integration endpoint field,
 * can reach OAuth credentials — would otherwise be exfiltrated.
 */
class ApiPath extends Value
{
    public const ALLOWED_HOST_SUFFIX = '.violet.io';
    public const ALLOWED_HOST_EXACT = 'violet.io';

    public function beforeSave()
    {
        $value = (string) $this->getValue();

        if ($value === '') {
            return parent::beforeSave();
        }

        if (!self::isAllowed($value)) {
            throw new LocalizedException(
                __('The Violet API path override must be an https URL on *.violet.io, without credentials, a query or a fragment.')
            );
        }

        return parent::beforeSave();
    }

    /**
     * @param string $url
     */
    public static function isAllowed($url): bool
    {
        if (!is_string($url) || $url === '') {
            return false;
        }

        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }

        if (strtolower($parts['scheme']) !== 'https') {
            return false;
        }

        // endpoints are appended to the override, so it must be a plain base path: credentials,
        // a query or a fragment would end up in front of every endpoint
        // (strpbrk as well: before PHP 8.0, parse_url drops an empty query or fragment, as in "…/v1/?")
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || strpbrk($url, '?#@') !== false
        ) {
            return false;
        }

        $host = strtolower($parts['host']);
        if ($host === self::ALLOWED_HOST_EXACT) {
            return true;
        }

        $suffix = self::ALLOWED_HOST_SUFFIX;
        return substr($host, -strlen($suffix)) === $suffix;
    }
}
