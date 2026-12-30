<?php

declare(strict_types=1);

namespace Iyzico\Kolai\Model\Product;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Review\Model\ReviewFactory;

/**
 * Finds the configurable a variant is sold under. Kolai calls with whatever id
 * the merchant's feed carries, which may be a parent's or a variant's.
 */
class VariantParentResolver
{
    private ResourceConnection $resource;

    private MetadataPool $metadataPool;

    private CollectionFactory $collectionFactory;

    private Visibility $visibility;

    private ReviewFactory $reviewFactory;

    private CatalogSupport $catalog;

    public function __construct(
        ResourceConnection $resource,
        MetadataPool $metadataPool,
        CollectionFactory $collectionFactory,
        Visibility $visibility,
        ReviewFactory $reviewFactory,
        CatalogSupport $catalog
    ) {
        $this->resource          = $resource;
        $this->metadataPool      = $metadataPool;
        $this->collectionFactory = $collectionFactory;
        $this->visibility        = $visibility;
        $this->reviewFactory     = $reviewFactory;
        $this->catalog           = $catalog;
    }

    /**
     * Only parents a shopper can reach count: enabled, visible, in the current
     * store. Ids without one are absent from the result. A variant shared by
     * several configurables gets the one with the lowest id.
     *
     * @param int[] $productIds
     * @return array<int,Product> variant id => parent, with URL and rating summary loaded
     */
    public function resolve(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $links = $this->links($productIds);
        if ($links === []) {
            return [];
        }

        $collection = $this->collectionFactory->create();
        $collection->addStoreFilter($this->catalog->storeId())
            ->addAttributeToSelect($this->catalog->existingAttributes(['name', 'url_key', 'status', 'visibility']))
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('visibility', ['in' => $this->visibility->getVisibleInSiteIds()])
            ->addIdFilter(array_values(array_unique(array_column($links, 'parent_id'))));
        $collection->addUrlRewrite();
        // Keeps out-of-stock parents in; see CatalogSupport::addStock().
        $this->catalog->addStock($collection);
        $collection->load();
        $this->reviewFactory->create()->appendSummary($collection);

        $parents = [];
        foreach ($links as $link) {
            $parent = $collection->getItemById($link['parent_id']);
            if ($parent instanceof Product && !isset($parents[$link['variant_id']])) {
                $parents[$link['variant_id']] = $parent;
            }
        }

        return $parents;
    }

    /**
     * Read directly because ConfigurableResource::getParentIdsByChild() accepts
     * several children but does not say which parent belongs to which.
     *
     * @param int[] $productIds
     * @return array<int,array{variant_id:int,parent_id:int}> lowest parent id first
     */
    private function links(array $productIds): array
    {
        $connection = $this->resource->getConnection();
        // entity_id in Open Source, row_id in Adobe Commerce.
        $linkField = $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();

        $rows = $connection->fetchAll(
            $connection->select()
                ->from(['l' => $this->resource->getTableName('catalog_product_super_link')], ['variant_id' => 'product_id'])
                ->join(
                    ['e' => $this->resource->getTableName('catalog_product_entity')],
                    'e.' . $linkField . ' = l.parent_id',
                    ['parent_id' => 'entity_id']
                )
                ->where('l.product_id IN (?)', array_map('intval', $productIds))
                ->order('e.entity_id ASC')
        );

        return array_map(static function (array $row): array {
            return ['variant_id' => (int) $row['variant_id'], 'parent_id' => (int) $row['parent_id']];
        }, $rows);
    }
}
