<?php

namespace Tests\Traits;

use Phax\Foundation\AppService;
use Phax\Mvc\Model;
use Phax\Traits\AutoSlug;
use PHPUnit\Framework\TestCase;

class SlugDefaultModel extends Model
{
    use AutoSlug;

    protected string $table = 'phpunit_auto_slug';

    public int $id = 0;
    public string $slug = '';
    public string $title = '';
}

class SlugCustomModel extends SlugDefaultModel
{
    protected function slugConfig(): array
    {
        return [
            'prefix' => 'asg-',
            'version' => 'v1',
            'separator' => '_',
            'id_position' => 'suffix',
            'encoding' => 'base36',
            'random_bytes' => 12,
        ];
    }
}

class SlugHexModel extends SlugDefaultModel
{
    protected function slugConfig(): array
    {
        return [
            'prefix' => 'hex-',
            'encoding' => 'hex',
            'random_bytes' => 6,
        ];
    }
}

class SlugAesModel extends SlugDefaultModel
{
    protected function slugConfig(): array
    {
        return [
            'prefix' => 'aes-',
            'version' => 'v1',
            'encoding' => 'aes',
            'slug_key' => 'phpunit-model-key-a',
            'random_bytes' => 8,
        ];
    }
}

class SlugAesOtherKeyModel extends SlugDefaultModel
{
    protected function slugConfig(): array
    {
        return [
            'prefix' => 'aes-',
            'version' => 'v1',
            'encoding' => 'aes',
            'slug_key' => 'phpunit-model-key-b',
            'random_bytes' => 8,
        ];
    }
}

class AutoSlugTest extends TestCase
{
    protected function setUp(): void
    {
        $pdo = AppService::pdo();
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `phpunit_auto_slug` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `slug` VARCHAR(160) NOT NULL DEFAULT "",
                `title` VARCHAR(64) NOT NULL DEFAULT "",
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_auto_slug` (`slug`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $pdo->exec('DELETE FROM `phpunit_auto_slug`');
    }

    protected function tearDown(): void
    {
        AppService::pdo()->exec('DROP TABLE IF EXISTS `phpunit_auto_slug`');
    }

    public function testMakeSlugDefaultFormat(): void
    {
        $model = new SlugDefaultModel();
        $slug = $model->makeSlug(42);

        $this->assertMatchesRegularExpression('/^42-[0-9a-f]{16}$/', $slug);
        $parsed = $model->parseSlug($slug);
        $this->assertSame(42, $parsed['id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $parsed['random']);
    }

    public function testRandomSuffixDiffers(): void
    {
        $model = new SlugDefaultModel();
        $this->assertNotSame($model->makeSlug(1), $model->makeSlug(1));
    }

    public function testCustomFormatWithBase36SuffixPositionAndVersion(): void
    {
        $model = new SlugCustomModel();
        $slug = $model->makeSlug(35);

        // base36(35) = z
        $this->assertMatchesRegularExpression('/^v1_asg-[0-9a-f]{24}_z$/', $slug);
        $this->assertSame(35, $model->parseSlug($slug)['id']);
    }

    public function testHexEncoding(): void
    {
        $model = new SlugHexModel();
        $slug = $model->makeSlug(255);

        $this->assertMatchesRegularExpression('/^hex-ff-[0-9a-f]{12}$/', $slug);
        $this->assertSame(255, $model->parseSlug($slug)['id']);
    }

    public function testAesEncodingUsesModelSpecificKey(): void
    {
        $model = new SlugAesModel();
        $slug = $model->makeSlug(7);

        // AES 输出为 hex，避免 '-' 与默认分隔符冲突
        $this->assertMatchesRegularExpression('/^v1-aes-[0-9a-f]{32}-[0-9a-f]{16}$/', $slug);
        $this->assertSame(7, $model->parseSlug($slug)['id']);

        $otherKeyModel = new SlugAesOtherKeyModel();
        $this->assertNull($otherKeyModel->parseSlug($slug));
    }

    public function testParseRejectsMalformedSlugs(): void
    {
        $model = new SlugDefaultModel();

        $this->assertNull($model->parseSlug(''));
        $this->assertNull($model->parseSlug('abc'));
        $this->assertNull($model->parseSlug('42-xyz'));          // 随机串非 hex
        $this->assertNull($model->parseSlug('42-aaaaaaaaaaaaaaaa-extra'));
        $this->assertNull($model->parseSlug('0042-aaaaaaaaaaaaaaaa')); // 非规范 id
        $this->assertNull((new SlugCustomModel())->parseSlug('42-aaaaaaaaaaaaaaaa'));
    }

    public function testSaveGeneratesSlugAndFindBySlugWorks(): void
    {
        $model = new SlugDefaultModel();
        $model->title = 'test';
        $this->assertTrue($model->save());

        $this->assertGreaterThan(0, $model->id);
        $this->assertMatchesRegularExpression('/^\d+-[0-9a-f]{16}$/', $model->slug);
        $this->assertSame($model->id, $model->parseSlug($model->slug)['id']);

        $found = SlugDefaultModel::findBySlug($model->slug);
        $this->assertNotNull($found);
        $this->assertSame($model->id, $found->id);

        // 篡改随机串后不应命中
        $tampered = preg_replace('/[0-9a-f]$/', 'f', $model->slug);
        if ($tampered === $model->slug) {
            $tampered = substr($model->slug, 0, -1) . '0';
        }
        $this->assertNull(SlugDefaultModel::findBySlug($tampered));
    }

    public function testSaveKeepsExplicitSlugAndDoesNotRegenerateOnUpdate(): void
    {
        $model = new SlugDefaultModel();
        $model->title = 'test';
        $model->slug = 'manual-slug';
        $this->assertTrue($model->save());
        $this->assertSame('manual-slug', $model->slug);

        $model->title = 'updated';
        $this->assertTrue($model->save());
        $this->assertSame('manual-slug', $model->slug);
    }

    public function testFindBySlugReturnsNullForUnparsableSlug(): void
    {
        $this->assertNull(SlugDefaultModel::findBySlug('not-a-generated-slug'));
    }
}
