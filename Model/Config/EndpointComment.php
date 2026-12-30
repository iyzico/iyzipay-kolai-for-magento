<?php

declare(strict_types=1);

namespace Iyzico\Kolai\Model\Config;

use Iyzico\Kolai\Model\Api\Dispatcher;
use Magento\Config\Model\Config\CommentInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Escaper;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Comment under "Entegrasyon aktif" showing the store's real endpoint URL
 * instead of a placeholder, so the admin can copy it straight into Kolai.
 *
 * Built from the link base URL of the store that serves the scope being
 * edited, so it carries the store code and index.php whenever the store's
 * own URLs do — the router only sees the path after them, and Kolai has to
 * sign the exact path it calls (see AUTH.md).
 */
class EndpointComment implements CommentInterface
{
    private StoreManagerInterface $storeManager;

    private RequestInterface $request;

    private Escaper $escaper;

    public function __construct(
        StoreManagerInterface $storeManager,
        RequestInterface $request,
        Escaper $escaper
    ) {
        $this->storeManager = $storeManager;
        $this->request = $request;
        $this->escaper = $escaper;
    }

    /**
     * @param string $elementValue
     */
    public function getCommentText($elementValue): string
    {
        $prefix = (string) __('Kapalıyken Kolai uçları isteği reddeder.');

        try {
            $url = $this->resolveStore()->getBaseUrl(UrlInterface::URL_TYPE_LINK, true)
                . Dispatcher::PATH_PREFIX;
        } catch (\Throwable $e) {
            $url = 'https://magaza-adresiniz/' . Dispatcher::PATH_PREFIX;
        }

        return sprintf(
            '%s %s <code>%s</code>',
            $this->escaper->escapeHtml($prefix),
            $this->escaper->escapeHtml(__('Uç adresi:')),
            $this->escaper->escapeHtml($url)
        );
    }

    /**
     * The section is editable at default and website scope; at website scope
     * use that website's default store view, otherwise the global default.
     */
    private function resolveStore(): StoreInterface
    {
        $websiteId = $this->request->getParam('website');
        if ($websiteId !== null && $websiteId !== '') {
            $store = $this->storeManager->getWebsite($websiteId)->getDefaultStore();
            if ($store instanceof Store) {
                return $store;
            }
        }

        return $this->storeManager->getDefaultStoreView()
            ?? $this->storeManager->getStore(Store::DEFAULT_STORE_ID);
    }
}
