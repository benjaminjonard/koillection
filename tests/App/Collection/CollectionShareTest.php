<?php

declare(strict_types=1);

namespace App\Tests\App\Collection;

use App\Enum\VisibilityEnum;
use App\Tests\AppTestCase;
use App\Tests\Factory\CollectionFactory;
use App\Tests\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class CollectionShareTest extends AppTestCase
{
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->followRedirects();
    }

    public function test_share_modal_has_distinct_messages_for_private_user_and_private_page(): void
    {
        // Arrange
        $user = UserFactory::createOne(['visibility' => VisibilityEnum::VISIBILITY_PUBLIC]);
        $this->client->loginUser($user);
        $collection = CollectionFactory::createOne(['owner' => $user, 'visibility' => VisibilityEnum::VISIBILITY_PRIVATE]);

        // Act
        $crawler = $this->client->request(Request::METHOD_GET, '/collections/' . $collection->getId());

        // Assert
        $this->assertResponseIsSuccessful();
        $modal = $crawler->filter('#modal-share');
        $this->assertSame('public', $modal->attr('data-user-visibility'));
        $this->assertSame("Your profile is set to private, you can't share this page.", $modal->attr('data-message-private-user'));
        $this->assertStringStartsWith('This page is private', $modal->attr('data-message-private-entity'));
        $this->assertSame('private', $crawler->filter('.btn-share')->attr('data-visibility'));
    }
}
