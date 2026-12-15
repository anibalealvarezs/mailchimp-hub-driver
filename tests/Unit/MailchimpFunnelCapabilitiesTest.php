<?php

declare(strict_types=1);

namespace Tests\Unit;

use Anibalealvarezs\ApiDriverCore\Enums\FunnelRole;
use Anibalealvarezs\ApiDriverCore\Enums\FunnelStage;
use Anibalealvarezs\ApiDriverCore\Interfaces\FunnelCapabilityProviderInterface;
use Anibalealvarezs\MailchimpHubDriver\Drivers\MailchimpDriver;
use PHPUnit\Framework\TestCase;

final class MailchimpFunnelCapabilitiesTest extends TestCase
{
    public function testMailchimpMultiRoleFunnelCapabilities(): void
    {
        $this->assertTrue(is_subclass_of(MailchimpDriver::class, FunnelCapabilityProviderInterface::class));
        $this->assertSame([FunnelRole::CRM_MESSAGING, FunnelRole::COMMERCE_STORE], MailchimpDriver::getFunnelRoles());
        $this->assertFalse(MailchimpDriver::supportsObjectiveSplitting());

        $signals = MailchimpDriver::getFunnelStageSignals();
        $this->assertArrayHasKey(FunnelStage::MOFU->value, $signals);
        $this->assertContains('opens', $signals[FunnelStage::MOFU->value]['metrics']);
        $this->assertContains('clicks', $signals[FunnelStage::MOFU->value]['metrics']);
        $this->assertArrayHasKey(FunnelStage::BOFU->value, $signals);
        $this->assertContains('orders', $signals[FunnelStage::BOFU->value]['metrics']);
        $this->assertContains('revenue', $signals[FunnelStage::BOFU->value]['value_metrics']);
        $this->assertArrayHasKey(FunnelStage::RETENTION->value, $signals);

        $bridge = MailchimpDriver::getIdentityBridgeCapabilities();
        $this->assertTrue($bridge['participates_in_journeys']);
        $this->assertSame('both', $bridge['role']);
    }
}
