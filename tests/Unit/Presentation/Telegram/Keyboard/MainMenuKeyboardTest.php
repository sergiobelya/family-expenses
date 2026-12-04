<?php

namespace App\Tests\Unit\Presentation\Telegram\Keyboard;

use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Keyboard\MainMenuKeyboard;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class MainMenuKeyboardTest extends TestCase
{
    public function testItBuildsCompactKeyboardWithAddExpenseButton(): void
    {
        $keyboard = $this->createKeyboard();

        self::assertSame(
            [['common.main_menu', 'main_menu.add_expense']],
            $keyboard->build()['keyboard'],
        );
    }

    public function testItBuildsCompactKeyboardWithContinueExpenseButtonWhenDraftIsActive(): void
    {
        $keyboard = $this->createKeyboard();

        self::assertSame(
            [['common.main_menu', 'main_menu.continue_expense_reply']],
            $keyboard->build(true)['keyboard'],
        );
    }

    public function testItBuildsFullMenuOnlyWhenRequested(): void
    {
        $keyboard = $this->createKeyboard();

        self::assertSame([
            [['text' => 'main_menu.continue_expense', 'callback_data' => 'menu:continue']],
            [
                ['text' => 'main_menu.reports', 'callback_data' => 'menu:reports'],
                ['text' => 'main_menu.history', 'callback_data' => 'menu:history'],
            ],
            [
                ['text' => 'main_menu.stores', 'callback_data' => 'menu:stores'],
                ['text' => 'main_menu.categories', 'callback_data' => 'menu:categories'],
            ],
            [
                ['text' => 'main_menu.members', 'callback_data' => 'menu:members'],
                ['text' => 'main_menu.recurring', 'callback_data' => 'menu:recurring'],
            ],
            [
                ['text' => 'main_menu.settings', 'callback_data' => 'menu:settings'],
            ],
            [
                ['text' => 'main_menu.switch_family', 'callback_data' => 'menu:switch'],
            ],
        ], $keyboard->buildFull(true, true)['inline_keyboard']);
    }

    public function testFullMenuCallbackMapsBackToItsTextButton(): void
    {
        self::assertSame('main_menu.history', $this->createKeyboard()->textForFullMenuCallback('menu:history'));
        self::assertNull($this->createKeyboard()->textForFullMenuCallback('unknown:action'));
    }

    public function testFullMenuDoesNotIncludeCreateFamilyAction(): void
    {
        $buttons = array_merge(...$this->createKeyboard()->buildFull()['inline_keyboard']);

        self::assertNotContains(CallbackActions::FAMILY_CREATE_START, array_column($buttons, 'callback_data'));
        self::assertNotContains('menu:switch', array_column($buttons, 'callback_data'));
    }

    public function testMainMenuButtonIsRecognizedButIsNotFamilyScoped(): void
    {
        $keyboard = $this->createKeyboard();

        self::assertTrue($keyboard->isMenuButton('common.main_menu'));
        self::assertFalse($keyboard->isFamilyScopedButton('common.main_menu'));
    }

    public function testContinueExpenseButtonRecognizesBothLabels(): void
    {
        $keyboard = $this->createKeyboard();

        self::assertTrue($keyboard->isContinueExpenseButton('main_menu.continue_expense'));
        self::assertTrue($keyboard->isContinueExpenseButton('main_menu.continue_expense_reply'));
        self::assertTrue($keyboard->isMenuButton('main_menu.continue_expense_reply'));
        self::assertTrue($keyboard->isFamilyScopedButton('main_menu.continue_expense_reply'));
    }

    private function createKeyboard(): MainMenuKeyboard
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);

        return new MainMenuKeyboard($translator);
    }
}
