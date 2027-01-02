<?php

namespace App\Tests\Unit\Presentation\Telegram\Notification;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FamilyJoinedNotificationTranslationsTest extends KernelTestCase
{
    public function testJoinedNotificationsAndFallbacksAreLocalized(): void
    {
        $translator = static::getContainer()->get('translator');
        self::assertInstanceOf(TranslatorInterface::class, $translator);

        $localizedNames = [
            'en' => '👋 A new family member: <b>Ada</b>.',
            'uk' => '👋 Новий учасник вашої сім\'ї: <b>Ada</b>.',
            'pl' => '👋 Nowa osoba w Twojej rodzinie: <b>Ada</b>.',
            'ru' => '👋 Новый участник вашей семьи: <b>Ada</b>.',
        ];
        foreach ($localizedNames as $locale => $expected) {
            self::assertSame(
                $expected,
                $translator->trans('family.members.joined_notification', ['%{display_name}' => 'Ada'], null, $locale),
            );
        }

        $localizedFallbacks = [
            'en' => '👋 A new member has joined your family.',
            'uk' => '👋 До вашої сім\'ї приєднався новий учасник.',
            'pl' => '👋 Do Twojej rodziny dołączyła nowa osoba.',
            'ru' => '👋 К вашей семье присоединился новый участник.',
        ];
        foreach ($localizedFallbacks as $locale => $expected) {
            self::assertSame(
                $expected,
                $translator->trans('family.members.joined_notification_unknown', [], null, $locale),
            );
        }
    }
}
