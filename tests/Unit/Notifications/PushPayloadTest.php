<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Services\Notifications\DeliveryCondition;
use App\Services\Notifications\FcmMessage;
use App\Services\Notifications\PushPayload;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class PushPayloadTest extends TestCase
{
    #[Test]
    public function document_identity_is_independent_of_shared_title_reference_and_supplied_key(): void
    {
        $time = CarbonImmutable::parse('2026-12-05T22:00:00Z');
        $licence = new PushPayload('document_expiring', ['document' => 'licence'], notificationTag: 'shared', collapseKey: 'shared', dedupeKey: 'same');
        $insurance = new PushPayload('document_expiring', ['document' => 'insurance'], notificationTag: 'shared', collapseKey: 'shared', dedupeKey: 'same');
        $repeat = new PushPayload('document_expiring', ['document' => 'licence'], dedupeKey: 'same');
        $review = new PushPayload('document_reviewed', ['document' => 'licence'], dedupeKey: 'same');

        $this->assertNotSame($licence->dedupeIdentity('shared'), $insurance->dedupeIdentity('shared'));
        $this->assertSame($licence->dedupeIdentity('shared'), $repeat->dedupeIdentity('different'));
        $this->assertNotSame($licence->dedupeIdentity('shared'), $review->dedupeIdentity('shared'));
        $this->assertNotSame($licence->visibleTag($time), $insurance->visibleTag($time));
        $this->assertSame($licence->visibleTag($time), $review->visibleTag($time));
        $this->assertStringEndsWith('2026-12-06', $licence->visibleTag($time));
        $this->assertNotSame($licence->transportCollapseKey(), $insurance->transportCollapseKey());
    }

    #[Test]
    public function a_condition_can_only_shorten_the_snapshot_deadline_and_survives_serialization(): void
    {
        $time = CarbonImmutable::parse('2026-12-05T08:00:00Z');
        $condition = new DeliveryCondition('offer', 'testing', 1, 2, 3, $time->addSeconds(20));
        $push = new PushPayload('ride_offer', expiresAt: $time->addHour(), condition: $condition);

        $restored = unserialize(serialize($push));
        $this->assertTrue($restored->deadline($time)->equalTo($condition->expiresAt));
        $this->assertSame(3, $restored->condition->offerId);
        $this->assertTrue((new PushPayload('system'))->deadline($time)->equalTo($time->addHour()));
    }

    #[Test]
    public function data_only_messages_have_no_notification_block_even_with_channel_and_tag(): void
    {
        $message = new FcmMessage('testing', 'Title', 'Body', ['type' => 'ride_offer'], CarbonImmutable::now()->addSeconds(20), true, true, 'rider_updates', 'offer', 'tag');
        $wire = $message->wire('device')['message'];

        $this->assertArrayNotHasKey('notification', $wire);
        $this->assertArrayNotHasKey('notification', $wire['android']);
        $this->assertSame('HIGH', $wire['android']['priority']);
        $this->assertMatchesRegularExpression('/^(19|20)s$/', $wire['android']['ttl']);
    }

    #[Test]
    #[DataProvider('invalidData')]
    public function push_data_rejects_nonstring_and_reserved_fields(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PushPayload('ride_offer', $data);
    }

    public static function invalidData(): array
    {
        return [
            'integer value' => [['offerId' => 4]],
            'array value' => [['offerId' => ['4']]],
            'reserved type' => [['type' => 'system']],
            'reserved title' => [['title' => 'override']],
            'provider reserved' => [['google.test' => 'value']],
        ];
    }
}
