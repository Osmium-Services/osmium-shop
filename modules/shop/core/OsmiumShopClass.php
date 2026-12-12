<?php

declare(strict_types=1);

namespace Osmium\Modules\Shop\Core;

use Osmium\Core\Osmium;
use Osmium\Modules\Shop\Core\OsmiumShopModel;

#[\AllowDynamicProperties]
class OsmiumShop
{
    public OsmiumShopModel $model;
    public ?int $categoryID = null;
    public ?int $productID = null;
    /** @var array<string, mixed>|null */
    public ?array $brand = null; // The brand whose own page this is, else null
    public ?int $osmiumPageID = null;

    public function __construct(private Osmium $osmium)
    {
        $this->initAutoloader();
        $this->loadModel(\dirname(__DIR__) . '/config/models/models.json.php');
        $modelRegistry = $this->osmium->model;
        if ($modelRegistry === null) throw new \RuntimeException('Model registry is not loaded');

        $this->setOsmiumPageID($modelRegistry->page->id);
        $this->setCategoryID();
        $this->setBrand();
        $this->setProductID();
    }

    public function loadModel(string $configFilePath): object
    {
        $dataSource = $this->osmium->dataSource;
        if ($dataSource === null) throw new \RuntimeException('Database is not connected');

        $fileSystem = $this->osmium->fileSystem;
        if ($fileSystem === null) throw new \RuntimeException('File system helper is not loaded');

        $this->model = new OsmiumShopModel(
            $dataSource,
            $fileSystem->readJSONFile($configFilePath)
        );

        return $this;
    }

    public function addSalesTax(
        float $priceExcludingTax,
        float $taxRatePercent = 20.0
    ): float {
        return $priceExcludingTax + ($priceExcludingTax * ($taxRatePercent / 100));
    }

    /**
     * @return array{savings: string, savingsPercent: int}
     */
    public function getSavingsOnRRP(
        float $priceExcTax,
        float $rrpExcTax,
        float $taxRatePercent = 20.0
    ): array {
        $rrp            = $this->addSalesTax($rrpExcTax, $taxRatePercent);
        $selling        = $this->addSalesTax($priceExcTax, $taxRatePercent);
        $savings        = number_format($rrp - $selling, 2);
        $savingsPercent = $this->getSavingsPercent($rrp, $selling);

        return [
            'savings' => $savings,
            'savingsPercent' => $savingsPercent
        ];
    }

    public function getSavingsPercent(float $originalPrice, float $discountedPrice): int
    {
        $eitherZero = $originalPrice == 0 || $discountedPrice == 0;
        if ($eitherZero) return 0;

        $savings = $originalPrice - $discountedPrice;

        return (int) round(($savings / $originalPrice) * 100, 0);
    }

    private function initAutoloader(): void
    {
        spl_autoload_register(
            function ($class) {
                $folders = [__DIR__, \dirname(__DIR__) . '/models'];
                foreach ($folders as $folder) {
                    $classPath = $folder . '/' . $class . '.php';
                    $classExists = file_exists($classPath);
                    if ($classExists) {
                        require $classPath;
                        return;
                    }
                }
            }
        );
    }

    private function setOsmiumPageID(int $pageID): static
    {
        $this->osmiumPageID = $pageID;

        return $this;
    }

    private function setCategoryID(): static
    {
        $this->categoryID =
            $this->model->productCategoryPage->categoryIDByPageID(
                $this->osmiumPageID
            );

        return $this;
    }

    private function setBrand(): static
    {
        $this->brand = $this->model->brand->byPageID($this->osmiumPageID); // @phpstan-ignore property.notFound (models are loaded from models.json.php at runtime)

        return $this;
    }

    private function setProductID(): static
    {
        $pageID = $this->osmiumPageID;
        if ($pageID === null) {
            $this->productID = null;

            return $this;
        }

        $this->productID = $this->model->productPage->getProductIDByPageID($pageID);

        return $this;
    }
}

// Backward compatibility alias
\class_alias(OsmiumShop::class, 'OsmiumShop');
