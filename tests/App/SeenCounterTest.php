<?php

declare(strict_types=1);

namespace App\Tests\App;

use App\Enum\VisibilityEnum;
use App\Tests\AppTestCase;
use App\Tests\Factory\CollectionFactory;
use App\Tests\Factory\ItemFactory;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class SeenCounterTest extends AppTestCase
{
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    #[TestWith([VisibilityEnum::VISIBILITY_PUBLIC, 200, 1])]
    #[TestWith([VisibilityEnum::VISIBILITY_PRIVATE, 404, 0])]
    public function test_seen_counter_with_anonymous(string $visibility, int $statusCode, int $seenCounter): void
    {
        // Arrange
        $user = UserFactory::createOne(['visibility' => VisibilityEnum::VISIBILITY_PUBLIC]);
        $collection = CollectionFactory::createOne(['owner' => $user, 'visibility' => $visibility]);
        $item = ItemFactory::createOne(['name' => 'Frieren #1', 'collection' => $collection, 'owner' => $user, 'visibility' => $visibility, 'seenCounter' => 0]);

        // Act
        $this->client->request(Request::METHOD_GET, "/user/{$user->getUsername()}/items/{$item->getId()}");

        // Assert
        $this->assertResponseStatusCodeSame($statusCode);
        $this->assertSame($seenCounter, $this->getSeenCounter('koi_item', $item->getId()));
    }

    public function test_seen_counter_with_other_user_logged(): void
    {
        // Arrange
        $owner = UserFactory::createOne();
        $collection = CollectionFactory::createOne(['owner' => $owner, 'seenCounter' => 0]);
        $this->client->loginUser(UserFactory::createOne());
        self::getContainer()->get('doctrine')->getManager()->clear();

        // Act
        $this->client->request(Request::METHOD_GET, '/collections/' . $collection->getId());

        // Assert
        $this->assertResponseStatusCodeSame(404);
        $this->assertSame(0, $this->getSeenCounter('koi_collection', $collection->getId()));
    }

    private function getSeenCounter(string $table, string $id): int
    {
        return (int) self::getContainer()->get('doctrine')->getConnection()->fetchOne("SELECT seen_counter FROM {$table} WHERE id = ?", [$id]);
    }
}
