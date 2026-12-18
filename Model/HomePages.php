<?php

declare(strict_types=1);

namespace Brama\Waf\Model;

use Brama\LocalSettings;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The self-check URLs: the secure home pages of the active store views, the default store
 * view's first, as many as the engine checks.
 */
class HomePages
{
    public function __construct(private readonly StoreManagerInterface $stores)
    {
    }

    /**
     * @return array{urls: list<string>, left_out: list<string>} the URLs, and the codes of the
     *         store views whose home pages are not checked
     */
    public function pick(): array
    {
        $default = $this->stores->getDefaultStoreView();
        $views = array_filter($this->stores->getStores(), static fn ($store): bool => (bool) $store->isActive());
        usort($views, static fn ($a, $b): int => [$a->getId() !== $default?->getId(), (int) $a->getId()] <=> [$b->getId() !== $default?->getId(), (int) $b->getId()]);

        $urls = [];
        $leftOut = [];
        foreach ($views as $store) {
            $url = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true);
            if (\in_array($url, $urls, true)) {
                continue;
            }
            if (\count($urls) < LocalSettings::MAX_SELF_CHECK_URLS) {
                $urls[] = $url;
            } else {
                $leftOut[] = (string) $store->getCode();
            }
        }

        return ['urls' => $urls, 'left_out' => $leftOut];
    }
}
