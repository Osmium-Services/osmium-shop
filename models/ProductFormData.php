<?php

declare(strict_types=1);

namespace Osmium\Modules\Admin\Services;

use Osmium\Core\Osmium;

use const Osmium\Config\PAGES;

/**
 * Lookups the admin product add and edit screens need: dropdown lists,
 * category paths, linked pages, PDF and image state for one product.
 */
class ProductFormData
{
    public function __construct(private Osmium $osmium, private OsmiumAdmin $admin)
    {
    }


    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchBrands(): array
    {
        return $this->admin->model->brand->getActive();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchStatuses(): array
    {
        return $this->admin->model->status->getAll();
    }

    /**
     * @return list<array{id: mixed, label: mixed, path: string}>
     */
    public function fetchCategoriesWithPaths(): array
    {
        $allCategoriesRaw = $this->admin->model->productCategory->getSimpleList();
        $categoryLookup = \array_column(array: $allCategoriesRaw, column_key: null, index_key: 'id');

        $allCategories = [];
        foreach ($allCategoriesRaw as $cat) {
            $allCategories[] = $this->buildCategoryPath(cat: $cat, categoryLookup: $categoryLookup);
        }
        \usort($allCategories, fn($a, $b) => \strcmp(string1: $a['path'], string2: $b['path']));
        return $allCategories;
    }

    /**
     * @param array<string, mixed> $cat
     * @param array<int|string, array<string, mixed>> $categoryLookup
     * @return array{id: mixed, label: mixed, path: string}
     */
    private function buildCategoryPath(array $cat, array $categoryLookup): array
    {
        $path = [];
        $seen = [];
        $current = $cat;
        while ($current && !isset($seen[$current['id']])) { // Two categories inside each other would never end
            $seen[$current['id']] = true;
            \array_unshift($path, $current['label']);
            $current = $current['parent_id'] !== null ? ($categoryLookup[$current['parent_id']] ?? null) : null;
        }
        return ['id' => $cat['id'], 'label' => $cat['label'], 'path' => \implode(separator: ' › ', array: $path)];
    }

    /**
     * @return list<array{id: int, url: string, title: string}>
     */
    public function fetchParentPages(): array
    {
        $productPageIds = $this->admin->model->product->getProductPageIds();
        $qrPageIds = $this->admin->model->product->getQrPageIds();
        $allPages = $this->admin->model->page->getActive();

        $parentPages = [];
        foreach ($allPages as $page) {
            $pageId = (int)$page['id'];
            $url = $page['url'] ?? '';
            $isProductPage = \in_array(needle: $pageId, haystack: $productPageIds);
            if ($isProductPage) continue;
            $isQrPage = \in_array(needle: $pageId, haystack: $qrPageIds);
            if ($isQrPage) continue;
            $parentPages[] = ['id' => $pageId, 'url' => $url, 'title' => $page['title'] ?? ''];
        }
        \usort($parentPages, fn($a, $b) => \strcmp(string1: $a['url'], string2: $b['url']));
        return $parentPages;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchAllProducts(): array
    {
        $products = $this->admin->model->product->getAllWithBrand();
        foreach ($products as &$product) {
            $product['thumbnail'] = $this->buildProductThumbnail(
                brandName: $product['brand_name'] ?? '',
                modelName: $product['model_name'] ?? '',
            );
        }
        return $products;
    }

    private function buildProductThumbnail(string $brandName, string $modelName): string
    {
        $brandPath = ShopPaths::brand($brandName);
        $modelPath = ShopPaths::model($modelName);
        $basePath = '/shop/' . $brandPath . '/' . $modelPath . '/';
        $fileName = $brandPath . '-' . $modelPath;

        $thumbnailPath = $this->osmium->imagePath($basePath . 'thumb/' . $fileName);
        if ($thumbnailPath === '') {
            $thumbnailPath = $this->osmium->imagePath($basePath . 'medium/' . $fileName);
        }
        return $thumbnailPath;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchProductCategories(int $productId): array
    {
        return $this->admin->model->productCategory->getByProduct($productId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchProductPages(int $productId): array
    {
        $productPagesRaw = $this->admin->model->product->getPages($productId);

        /** @var array<string, array<string, mixed>> $pages PAGES is generated per site; typed loosely so no site's copy narrows it */
        $pages = PAGES;
        /** @var array<int|string, array<string, mixed>> $pagesById */
        $pagesById = [];
        foreach ($pages as $slug => $page) {
            $pageHasId = isset($page['id']);
            if ($pageHasId) $pagesById[$page['id']] = \array_merge($page, ['slug' => $slug]);
        }

        $productPages = [];
        foreach ($productPagesRaw as $pp) {
            $pageId = (int)$pp['page_id'];
            $pageIdMissing = !isset($pagesById[$pageId]);
            if ($pageIdMissing) continue;
            $productPages[] = [
                'page_id' => $pageId,
                'is_qr' => $pp['is_qr'],
                'title' => $pagesById[$pageId]['title'] ?? '',
                'url' => $pagesById[$pageId]['url'] ?? '',
                'description' => $pagesById[$pageId]['description'] ?? '',
                'robots' => $pagesById[$pageId]['robots'] ?? 'index,follow',
                'parent_page_id' => $pagesById[$pageId]['parent_page_id'] ?? null,
                'slug' => $pagesById[$pageId]['slug'] ?? '',
            ];
        }

        \usort(array: $productPages, callback: function ($a, $b) {
            $qrDiffers = $a['is_qr'] != $b['is_qr'];
            if ($qrDiffers) return $a['is_qr'] - $b['is_qr'];
            return \strcasecmp(string1: $a['title'], string2: $b['title']);
        });

        return $productPages;
    }

    /**
     * @param array<int, array<string, mixed>> $productPages
     * @return array<string, mixed>|null
     */
    public function findPrimaryProductPage(array $productPages): ?array
    {
        foreach ($productPages as $pp) {
            $isPrimaryPage = $pp['is_qr'] == 0;
            if ($isPrimaryPage) return $pp;
        }
        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchProductsWithTechspec(): array
    {
        return $this->admin->model->product->getWithTechspec();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchProductsWithFaq(): array
    {
        return $this->admin->model->product->getWithFaq();
    }

    /**
     * @param \Osmium\Modules\Shop\Models\ShopProduct $product
     * @return array<string, string|null>
     */
    public function buildPdfPaths($product): array
    {
        $pdfPaths = [];
        foreach (AdminShop::PDF_TYPES as $type) {
            $brandPath = $product->brandPath;
            $modelPath = $product->modelPath;
            $pdfDir = \ltrim(ShopPaths::productDir($brandPath, $modelPath), '/') . '/' . $type;
            $pdfFile = $brandPath . '-' . $modelPath . '-' . $type . '.pdf';
            $fullPath = $pdfDir . '/' . $pdfFile;
            $pdfPaths[$type] = \file_exists($fullPath) ? '/' . $fullPath : null;
        }
        return $pdfPaths;
    }

    /**
     * @param \Osmium\Modules\Shop\Models\ShopProduct $product
     * @return array<string, string>
     */
    public function buildImageUrls($product): array
    {
        $cacheBust = function (string $partial): string {
            $resolved = $this->osmium->imagePath($partial);
            if ($resolved === '') return '';
            return $this->admin->cacheBustedImagePath(imagePath: $resolved);
        };
        return [
            'main' => $cacheBust($product->imagePath('large')),
            'extra1' => $cacheBust($product->imagePath(imageSize: 'extra', imageType: 'extra1')),
            'extra2' => $cacheBust($product->imagePath(imageSize: 'extra', imageType: 'extra2')),
            'extra3' => $cacheBust($product->imagePath(imageSize: 'extra', imageType: 'extra3')),
            'extra4' => $cacheBust($product->imagePath(imageSize: 'extra', imageType: 'extra4')),
            'extra5' => $cacheBust($product->imagePath(imageSize: 'extra', imageType: 'extra5')),
            'warranty' => $cacheBust($product->imagePath(imageSize: 'extra', imageType: 'warranty')),
        ];
    }

    /**
     * Which of the fixed gallery slots actually have an uploaded image, so
     * the option-value "linked image" picker only offers real choices.
     *
     * @param \Osmium\Modules\Shop\Models\ShopProduct $product
     * @return array<string, bool>
     */
    public function buildAvailableImageSlots($product): array
    {
        $slots = ['main' => '', 'extra1' => 'extra1', 'extra2' => 'extra2', 'extra3' => 'extra3',
            'extra4' => 'extra4', 'extra5' => 'extra5', 'warranty' => 'warranty'];

        $fileSystem = $this->osmium->fileSystem;
        if ($fileSystem === null) throw new \RuntimeException('File system helper is not loaded');

        $available = [];
        foreach ($slots as $slot => $suffix) {
            $thumbPath = $this->osmium->imagePath($product->imagePath('thumb', $suffix));
            $available[$slot] = $fileSystem->fileExists(\ltrim($thumbPath, '/\\'));
        }

        return $available;
    }

    /**
     * @param \Osmium\Modules\Shop\Models\ShopProduct $product
     * @return array{large: bool, medium: bool, thumb: bool, webp: bool, avif: bool}
     */
    public function checkImageDerivations($product): array
    {
        return ProductImageFiles::derivations(brandPath: $product->brandPath, modelPath: $product->modelPath);
    }

    /**
     * @param array{large: bool, medium: bool, thumb: bool, webp: bool, avif: bool} $imageDerivations
     */
    public function shouldShowRegenerateButton(array $imageDerivations): bool
    {
        $hasLarge = $imageDerivations['large'];
        $missingSizes = !$imageDerivations['medium'] || !$imageDerivations['thumb'];
        $missingWebp = !$imageDerivations['webp'];
        $missingAvif = !$imageDerivations['avif'] && \function_exists('imageavif');
        return $hasLarge && ($missingSizes || $missingWebp || $missingAvif);
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>|null
     */
    public function findById(array $items, int $targetId, string $idKey = 'id'): ?array
    {
        foreach ($items as $item) {
            $isMatch = $item[$idKey] == $targetId;
            if ($isMatch) return $item;
        }
        return null;
    }
}
