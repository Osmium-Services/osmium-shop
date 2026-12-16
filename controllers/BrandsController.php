<?php

declare(strict_types=1);

namespace Osmium\Modules\Admin\Controllers;

use Osmium\Core\Library\Input;
use Osmium\Modules\Admin\Core\AdminController;
use Osmium\Core\Library\ImageUpload;
use Osmium\Core\Library\Strings;
use Osmium\Modules\Admin\Services\ShopBrandPages;
use Osmium\Modules\Shop\Models\ShopHtml;

require_once \Osmium\Core\Library\AdminPaths::path('core/AdminController.php');
require_once __DIR__ . '/../models/ShopHtml.php';

/**
 * Brands controller - handles all brand-related routes.
 *
 * Routes:
 *   - index()  → /admin/shop/brands/           (list view)
 *   - add()    → /admin/shop/brands/add/
 *   - edit()   → /admin/shop/brands/edit/?id=N
 *   - action() → /admin/shop/brands/action/    (AJAX operations)
 */
class BrandsController extends AdminController
{
    private const RECORD_TYPE = 'brand';
    private const LOGO_DIR = '/assets/images/shop/brands';
    private const LOGO_TYPES = ['jpg', 'png', 'gif', 'webp', 'svg'];
    private const LOGO_MAX_BYTES = 10 * 1024 * 1024;
    private const DESCRIPTION_MAX_BYTES = 65535;

    // =========================================================================
    // Public Actions (called from entry point files)
    // =========================================================================

    /**
     * List all brands (active and deleted).
     */
    public function index(): void
    {
        $lists = $this->loadListDefinitions('brands', __DIR__ . '/../lists');
        $this->data['admin']['lists'] = $lists;
        $this->data['admin']['recentBrands'] = $this->loadListRows($lists['recent'], $this->admin->model->brand);
        $this->data['admin']['brands'] = $this->loadListRows($lists['active'], $this->admin->model->brand);
        $this->data['admin']['deletedBrands'] = $this->loadListRows($lists['deleted'], $this->admin->model->brand);
        $this->data['admin']['activeEditors'] = $this->activeEditors(self::RECORD_TYPE);
        $this->data['admin']['isAdmin'] = $this->isAdmin();

        $this->setView('brands/index.phtml');
    }

    /**
     * Create a brand (add) or edit one (edit).
     */
    public function add(): void
    {
        $this->osmium->clearStashedQuerystring();

        $isPost = $this->isPost();
        if ($isPost) {
            $error = $this->handleFormSubmit();
            if ($error) $this->data['admin']['error'] = $error;
        }

        $this->prepareFormData(brandId: 0, brand: null);
        $this->setView('brands/add.phtml');
    }

    public function edit(): void
    {
        $stashedId = (int) $this->osmium->getStashedParam(key: 'id', default: 0);
        $this->osmium->clearStashedQuerystring();

        $isPost = $this->isPost();
        $brandId = $isPost ? Input::post()->int(key: 'id') : $stashedId; // The form posts to the clean address, so its id is in the body
        $noTarget = !$brandId;
        if ($noTarget) $this->redirect('shop/brands/');

        if ($isPost) {
            $error = $this->handleFormSubmit();
            if ($error) $this->data['admin']['error'] = $error;
        }

        $brand = $this->loadBrandForEdit($brandId);
        $this->prepareFormData(brandId: $brandId, brand: $brand);
        $this->setView('brands/edit.phtml');
    }

    /**
     * @param array<string, mixed>|null $brand
     */
    private function prepareFormData(int $brandId, ?array $brand): void
    {
        $this->data['admin']['brand'] = $brand ?? $this->getEmptyBrand();
        $this->data['admin']['brandId'] = $brandId;
        $this->data['admin']['showSavedMessage'] = $this->consumeSavedFlag();
        $this->data['admin']['error'] = $this->data['admin']['error'] ?? $this->consumePageError();
        $this->data['admin']['brandPagePrefix'] = ShopBrandPages::prefix($this->osmium->config->shop ?? null);
        $this->data['admin']['brandPageUrl'] = $this->brandPageUrl($brand);
        $this->data['admin']['pageTitle'] = $brandId
            ? \htmlspecialchars($brand['name'] ?? '')
            : 'Create Brand';
    }

    /**
     * Handle AJAX actions (delete, restore, permanently delete, presence).
     */
    public function action(): void
    {
        \header('Content-Type: application/json');

        $isPost = $this->isPost();
        if (!$isPost) $this->admin->jsonError('Method not allowed');

        $input = $this->admin->auth->getJsonInput();
        $action = $input['action'] ?? '';
        $id = (int) ($input['id'] ?? 0);

        $this->handlePresence(action: $action, input: $input, recordType: self::RECORD_TYPE);

        $csrfValid = $this->admin->auth->validateCsrfJson($input);
        if (!$csrfValid) {
            $this->admin->jsonError('Invalid request token. Please refresh and try again.'); // Validate CSRF
        }

        $missingParams = !$action || !$id;
        if ($missingParams) $this->admin->jsonError('Missing parameters'); // Validate parameters

        $recordName = $this->getRecordName($id);

        try {
            $result = match ($action) {
                'delete' => $this->softDelete($id),
                'restore' => $this->restore($id),
                'permanently_delete' => $this->hardDelete($id),
                default => throw new \InvalidArgumentException('Unknown action'),
            };

            $this->logAction(action: $action, id: $id, name: $recordName);
            $this->admin->jsonSuccess($result);
        } catch (\Exception $e) {
            $this->admin->jsonError($e->getMessage());
        }
    }

    // =========================================================================
    // Index Helpers
    // =========================================================================

    // =========================================================================
    // Edit Helpers
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    private function getEmptyBrand(): array
    {
        return [
            'id' => 0,
            'name' => '',
            'page_url' => null,
            'info_external' => '',
            'logo' => null,
            'description' => '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadBrandForEdit(int $brandId): array
    {
        $brand = $this->admin->model->brand->getById($brandId);

        if (!$brand) $this->redirect('shop/brands/');

        $this->openRecord(recordType: self::RECORD_TYPE, recordId: $brandId);

        return $brand;
    }

    private function consumeSavedFlag(): bool
    {
        $notSaved = !isset($_SESSION['brand_saved']);
        if ($notSaved) return false;

        unset($_SESSION['brand_saved']);
        return true;
    }

    private function consumePageError(): ?string
    {
        $error = $_SESSION['brand_page_error'] ?? null;
        unset($_SESSION['brand_page_error']);

        return $error;
    }

    /**
     * The address of the brand's own page, or null when it has none
     *
     * @param array<string, mixed>|null $brand
     */
    private function brandPageUrl(?array $brand): ?string
    {
        $pageId = (int) ($brand['page_id'] ?? 0);
        if (!$pageId) return null;

        $page = $this->admin->model->page->getById($pageId);

        return $page['url'] ?? null;
    }

    private function brandPages(): ShopBrandPages
    {
        return new ShopBrandPages($this->admin->model->brand, $this->admin->pages, new Strings());
    }

    /**
     * The "Create a page for this brand" tick: makes the page after the brand is saved. A refusal (such as the
     * address already being used) does not undo the save; the form shows it on the next screen.
     */
    private function createPageIfAsked(int $brandId): void
    {
        $asked = Input::post()->string(key: 'create_page') === '1';
        if (!$asked) return;

        $brand = $this->admin->model->brand->getById($brandId);
        $prefix = ShopBrandPages::prefix($this->osmium->config->shop ?? null);

        try {
            $pageId = $this->brandPages()->create($brand, $prefix);
        } catch (\Exception $e) {
            $_SESSION['brand_page_error'] = 'The brand is saved, but its page was not created: ' . $e->getMessage();

            return;
        }

        $this->admin->model->changelog->log(
            description: "Created the page for brand: {$brand['name']}",
            recordType: self::RECORD_TYPE,
            recordId: $brandId,
        );
    }

    /** A brand put in the bin takes its page with it; restoring the brand brings the page back */
    private function syncPageWithBrand(int $brandId, bool $binned): void
    {
        $pageId = (int) ($this->admin->model->brand->getById($brandId)['page_id'] ?? 0);
        if (!$pageId) return;

        if ($binned) $this->admin->model->page->softDelete($pageId, \date('Y-m-d H:i:s'));
        if (!$binned) $this->admin->model->page->restore($pageId);
        $this->admin->pages->regenerateRoutesFile();
    }

    private function handleFormSubmit(): ?string
    {
        $csrfValid = $this->admin->auth->validateCsrf();
        if (!$csrfValid) return 'Invalid form submission. Please try again.';

        $input = Input::post();
        $brandId = $input->nullableInt(key: 'id');
        $name = $input->string(key: 'name');
        $pageUrl = $brandId ? ($this->admin->model->brand->getById($brandId)['page_url'] ?? null) : null; // No longer on the form: an old value is kept as it was
        $infoExternal = $input->nullableString(key: 'info_external');

        $nameEmpty = empty($name);
        if ($nameEmpty) return 'Brand name is required';

        $tooLong = \mb_strlen($name) > 50 || \mb_strlen((string) $infoExternal) > 255; // The columns' sizes; the form's maxlength is only a courtesy
        if ($tooLong) return 'The name can be up to 50 characters and the external info up to 255';

        $isWebLink = $this->isWebLink($infoExternal);
        if (!$isWebLink) return 'The external info link must be a web address starting with http:// or https://';

        $description = $this->descriptionOrNull(ShopHtml::brand($input->string(key: 'description')));
        $isDescriptionTooLong = \strlen((string) $description) > self::DESCRIPTION_MAX_BYTES;
        if ($isDescriptionTooLong) return 'The description is too long';

        $upload = $_FILES['logo'] ?? null;
        $hasUpload = ImageUpload::wasUploaded($upload);
        $uploadError = $hasUpload ? $this->logoUpload()->errorFor($upload) : null;
        if ($uploadError) return $uploadError;

        $removeLogo = $input->string(key: 'remove_logo') === '1';
        $logoChange = ['upload' => $hasUpload ? $upload : null, 'remove' => $removeLogo];

        if ($brandId) {
            return $this->updateBrand(
                brandId: $brandId,
                name: $name,
                pageUrl: $pageUrl,
                infoExternal: $infoExternal,
                description: $description,
                logoChange: $logoChange,
            );
        } else {
            $this->insertBrand(
                name: $name,
                pageUrl: $pageUrl,
                infoExternal: $infoExternal,
                description: $description,
                logoChange: $logoChange,
            );
        }

        return null; // Never reached due to redirects
    }

    /** The editor sends empty markup such as <p><br></p> for a cleared field */
    private function descriptionOrNull(string $html): ?string
    {
        $text = \html_entity_decode(\strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $isBlank = \preg_replace('/[\s\x{00A0}]+/u', '', $text) === '';

        return $isBlank ? null : $html;
    }

    private function isWebLink(?string $link): bool
    {
        $isBlank = $link === null || $link === '';
        if ($isBlank) return true;

        $hasWebScheme = \preg_match('#^https?://[^\s]+$#i', $link) === 1;
        $isValidUrl = \filter_var($link, FILTER_VALIDATE_URL) !== false;

        return $hasWebScheme && $isValidUrl;
    }

    /**
     * @param array{upload: array<string, mixed>|null, remove: bool} $logoChange
     */
    private function updateBrand(
        int $brandId,
        string $name,
        ?string $pageUrl,
        ?string $infoExternal,
        ?string $description,
        array $logoChange,
    ): ?string {
        $brands = $this->admin->model->brand;
        $oldName = (string) ($brands->getById($brandId)['name'] ?? $name);
        $renameError = \Osmium\Modules\Admin\Services\BrandImageRename::run(
            brands: $brands,
            brandId: $brandId,
            oldName: $oldName,
            newName: $name,
            save: fn () => $this->saveBrandAndPage($brandId, $oldName, $name, $pageUrl, $infoExternal),
        );
        if ($renameError !== null) return $renameError;
        $brands->setDescription($brandId, $description);
        $this->applyLogoChange($brandId, $logoChange);

        $this->admin->model->changelog->log(
            description: "Updated brand: {$name}",
            recordType: self::RECORD_TYPE,
            recordId: $brandId,
        );

        $this->createPageIfAsked($brandId);

        $_SESSION['brand_saved'] = true;
        $this->redirect("shop/brands/edit/?id={$brandId}");

        return null; // Never reached due to redirect
    }

    /** The brand's own save, with its page following a rename; the page goes back if the save then fails. */
    private function saveBrandAndPage(int $brandId, string $oldName, string $name, ?string $pageUrl, ?string $infoExternal): void
    {
        $brands = $this->admin->model->brand;
        $pageId = (int) ($brands->getById($brandId)['page_id'] ?? 0);
        $page = $pageId && $oldName !== $name ? $this->admin->model->page->getById($pageId) : null;

        $before = $page ? $this->brandPages()->rename($page, $oldName, $name) : null;
        try {
            $brands->update($brandId, $name, $pageUrl, $infoExternal);
        } catch (\Throwable $e) {
            if ($before !== null) $this->brandPages()->restore($pageId, $before);
            throw $e;
        }
    }

    /**
     * @param array{upload: array<string, mixed>|null, remove: bool} $logoChange
     */
    private function insertBrand(
        string $name,
        ?string $pageUrl,
        ?string $infoExternal,
        ?string $description,
        array $logoChange,
    ): void {
        $newBrandId = $this->admin->model->brand->insert($name, $pageUrl, $infoExternal);
        $this->admin->model->brand->setDescription($newBrandId, $description);
        $this->applyLogoChange($newBrandId, $logoChange);

        $this->admin->model->changelog->log(
            description: "Created brand: {$name}",
            recordType: self::RECORD_TYPE,
            recordId: $newBrandId,
        );

        $this->createPageIfAsked($newBrandId);

        $_SESSION['brand_saved'] = true;
        $this->redirect("shop/brands/edit/?id={$newBrandId}");
    }

    /**
     * Store a newly uploaded logo (replacing any old one) or remove the current one.
     *
     * @param array{upload: ?array<string, mixed>, remove: bool} $logoChange
     */
    private function applyLogoChange(int $brandId, array $logoChange): void
    {
        $upload = $logoChange['upload'];
        $nothingToDo = $upload === null && !$logoChange['remove'];
        if ($nothingToDo) return;

        $directory = $_SERVER['DOCUMENT_ROOT'] . self::LOGO_DIR;
        $oldLogo = $this->admin->model->brand->getById($brandId)['logo'] ?? null;

        $newLogo = null;
        if ($upload !== null) {
            try {
                $newLogo = $this->logoUpload()->store($upload['tmp_name'], $directory, 'brand-' . $brandId . '-' . \bin2hex(\random_bytes(4))); // The name changes with every upload, so a replaced logo is never served from a browser's cache
            } catch (\RuntimeException $e) {
                $_SESSION['brand_saved'] = true;
                $this->redirect("shop/brands/edit/?id={$brandId}"); // The brand is saved; only the logo failed
            }
        }

        $this->admin->model->brand->setLogo($brandId, $newLogo);
        ImageUpload::delete($directory, $oldLogo);

        $this->admin->model->changelog->log(
            description: $newLogo ? 'Changed the logo of brand #' . $brandId : 'Removed the logo of brand #' . $brandId,
            recordType: self::RECORD_TYPE,
            recordId: $brandId,
        );
    }

    private function logoUpload(): ImageUpload
    {
        return new ImageUpload(self::LOGO_TYPES, self::LOGO_MAX_BYTES);
    }

    // =========================================================================
    // Action Helpers
    // =========================================================================

    private function getRecordName(int $id): string
    {
        $brand = $this->admin->model->brand->getById($id);
        return $brand['name'] ?? "Brand #{$id}";
    }

    /**
     * @return array{success: true, action: string, id: int}
     */
    private function softDelete(int $id): array
    {
        $this->ensureNoActiveProducts($id);
        $this->admin->model->brand->softDelete($id);
        $this->syncPageWithBrand($id, binned: true);
        return ['success' => true, 'action' => 'delete', 'id' => $id];
    }

    /**
     * @return array{success: true, action: string, id: int}
     */
    private function restore(int $id): array
    {
        $this->admin->model->brand->restore($id);
        $this->syncPageWithBrand($id, binned: false);
        return ['success' => true, 'action' => 'restore', 'id' => $id];
    }

    /**
     * @return array{success: true, action: string, id: int}
     */
    private function hardDelete(int $id): array
    {
        $notAdmin = !$this->isAdmin();
        if ($notAdmin) throw new \RuntimeException('Permission denied');

        $this->ensureNoLinkedProducts($id);
        $this->admin->model->brand->hardDelete($id);
        return ['success' => true, 'action' => 'permanently_delete', 'id' => $id];
    }

    private function ensureNoActiveProducts(int $id): void
    {
        $count = $this->admin->model->brand->countActiveProducts($id);

        $hasActiveProducts = $count > 0;
        if ($hasActiveProducts) {
            throw new \RuntimeException("Cannot delete: {$count} product(s) are using this brand");
        }
    }

    private function ensureNoLinkedProducts(int $id): void
    {
        $count = $this->admin->model->brand->countAllProducts($id);

        $hasLinkedProducts = $count > 0;
        if ($hasLinkedProducts) {
            throw new \RuntimeException("Cannot delete: {$count} product(s) are linked to this brand");
        }
    }

    private function logAction(string $action, int $id, string $name): void
    {
        $labels = [
            'delete' => 'Deleted',
            'restore' => 'Restored',
            'permanently_delete' => 'Permanently deleted',
        ];

        $label = $labels[$action] ?? \ucfirst($action);

        $this->admin->model->changelog->log(
            description: "{$label} brand: {$name}",
            recordType: self::RECORD_TYPE,
            recordId: $id,
        );
    }

    // =========================================================================
    // Shared Utilities
    // =========================================================================

    private function isPost(): bool
    {
        return $_SERVER['REQUEST_METHOD'] === 'POST';
    }
}
