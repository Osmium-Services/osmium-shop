<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Admin\Services;

use Osmium\Core\Library\ImageTools;
use Osmium\Modules\Admin\Services\CategoryImages;
use PHPUnit\Framework\TestCase;

require_once 'app/services/osmium-shop/models/CategoryImages.php';

final class CategoryImagesTest extends TestCase
{
    private string $root;
    private string $upload;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/category-images-' . \bin2hex(\random_bytes(4));
        $this->upload = $this->root . '.png';
        \imagepng(\imagecreatetruecolor(1600, 1000), $this->upload);
    }

    protected function tearDown(): void
    {
        @\unlink($this->upload);
        if (!\is_dir($this->root)) return;

        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? \rmdir($entry->getPathname()) : \unlink($entry->getPathname());
        }
        \rmdir($this->root);
    }

    private function store(string $kind): string
    {
        $file = ['error' => \UPLOAD_ERR_OK, 'size' => \filesize($this->upload), 'tmp_name' => $this->upload];

        return (new CategoryImages(new ImageTools(), $this->root))->store($kind, $file);
    }

    public function test_a_card_image_is_saved_as_jpg_webp_and_avif(): void
    {
        $name = $this->store('image');
        $folder = $this->root . '/shop/categories/' . $name;

        $this->assertSame([450, 338], \array_slice(\getimagesize($folder . '/' . $name . '.jpg') ?: [], 0, 2));
        $this->assertFileExists($folder . '/webp/' . $name . '.webp');
        $this->assertFileExists($folder . '/avif/' . $name . '.avif');
    }

    public function test_a_social_image_is_saved_as_jpg_only(): void
    {
        $name = $this->store('social_image');

        $this->assertSame([1200, 630], \array_slice(\getimagesize($this->root . '/social/' . $name . '.jpg') ?: [], 0, 2));
        $this->assertFileDoesNotExist($this->root . '/social/webp/' . $name . '.webp');
        $this->assertFileDoesNotExist($this->root . '/social/avif/' . $name . '.avif');
    }

    public function test_deleting_a_card_image_removes_every_copy(): void
    {
        $name = $this->store('image');

        (new CategoryImages(new ImageTools(), $this->root))->delete('image', $name);

        $this->assertDirectoryDoesNotExist($this->root . '/shop/categories/' . $name);
    }

    public function test_only_images_the_uploader_made_are_ever_deleted(): void
    {
        $upload = $this->store('social_image');
        $shareImage = $this->root . '/social/about-us-social.jpg';
        \copy($this->root . '/social/' . $upload . '.jpg', $shareImage);
        $images = new CategoryImages(new ImageTools(), $this->root);

        foreach (['about-us-social', 'cat-about-us', '../social/about-us-social'] as $name) $images->delete('social_image', $name);
        $this->assertFileExists($shareImage);

        $images->delete('social_image', $upload);
        $this->assertFileDoesNotExist($this->root . '/social/' . $upload . '.jpg');
    }
}
