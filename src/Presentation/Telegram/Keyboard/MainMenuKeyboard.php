<?php

namespace App\Presentation\Telegram\Keyboard;

use Symfony\Contracts\Translation\TranslatorInterface;

readonly class MainMenuKeyboard
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {}

    /**
     * @return array{keyboard: list<list<string>>, resize_keyboard: bool, is_persistent: bool}
     */
    public function build(bool $hasActiveDraft = false): array
    {
        return [
            'keyboard' => [[
                $this->translator->trans('common.main_menu'),
                $this->translator->trans(
                    $hasActiveDraft ? 'main_menu.continue_expense_reply' : 'main_menu.add_expense',
                ),
            ]],
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];
    }

    /**
     * @return array{inline_keyboard: list<list<array{text: string, callback_data: string}>>}
     */
    public function buildFull(bool $hasMultipleFamilies = false, bool $hasActiveDraft = false): array
    {
        $keyboard = [
            [$this->inlineButton(
                $hasActiveDraft ? 'main_menu.continue_expense' : 'main_menu.add_expense',
                $hasActiveDraft ? 'menu:continue' : 'menu:add',
            )],
            [
                $this->inlineButton('main_menu.reports', 'menu:reports'),
                $this->inlineButton('main_menu.history', 'menu:history'),
            ],
            [
                $this->inlineButton('main_menu.stores', 'menu:stores'),
                $this->inlineButton('main_menu.categories', 'menu:categories'),
            ],
            [
                $this->inlineButton('main_menu.members', 'menu:members'),
                $this->inlineButton('main_menu.recurring', 'menu:recurring'),
            ],
            [
                $this->inlineButton('main_menu.settings', 'menu:settings'),
            ],
        ];

        if ($hasMultipleFamilies) {
            $keyboard[] = [$this->inlineButton('main_menu.switch_family', 'menu:switch')];
        }

        return ['inline_keyboard' => $keyboard];
    }

    public function textForFullMenuCallback(?string $callbackData, ?string $locale = null): ?string
    {
        $translationKey = self::FULL_MENU_CALLBACKS[$callbackData ?? ''] ?? null;

        return $translationKey === null ? null : $this->translator->trans($translationKey, [], null, $locale);
    }

    public function isMenuButton(string $text, ?string $locale = null): bool
    {
        foreach (self::MENU_BUTTONS as $translationKey) {
            if ($text === $this->translator->trans($translationKey, [], null, $locale)) {
                return true;
            }
        }

        return false;
    }

    public function isContinueExpenseButton(string $text, ?string $locale = null): bool
    {
        return in_array($text, [
            $this->translator->trans('main_menu.continue_expense', [], null, $locale),
            $this->translator->trans('main_menu.continue_expense_reply', [], null, $locale),
        ], true);
    }

    public function isFamilyScopedButton(string $text): bool
    {
        foreach ([
            'main_menu.add_expense',
            'main_menu.continue_expense',
            'main_menu.continue_expense_reply',
            'main_menu.reports',
            'main_menu.history',
            'main_menu.stores',
            'main_menu.categories',
            'main_menu.members',
            'main_menu.recurring',
        ] as $translationKey) {
            if ($text === $this->translator->trans($translationKey)) {
                return true;
            }
        }

        return false;
    }

    private const array MENU_BUTTONS = [
        'common.main_menu',
        'main_menu.add_expense',
        'main_menu.continue_expense',
        'main_menu.continue_expense_reply',
        'main_menu.reports',
        'main_menu.history',
        'main_menu.stores',
        'main_menu.categories',
        'main_menu.members',
        'main_menu.recurring',
        'main_menu.settings',
        'main_menu.switch_family',
    ];

    /**
     * @return array{text: string, callback_data: string}
     */
    private function inlineButton(string $translationKey, string $callbackData): array
    {
        return [
            'text' => $this->translator->trans($translationKey),
            'callback_data' => $callbackData,
        ];
    }

    private const array FULL_MENU_CALLBACKS = [
        'menu:add' => 'main_menu.add_expense',
        'menu:continue' => 'main_menu.continue_expense',
        'menu:reports' => 'main_menu.reports',
        'menu:history' => 'main_menu.history',
        'menu:stores' => 'main_menu.stores',
        'menu:categories' => 'main_menu.categories',
        'menu:members' => 'main_menu.members',
        'menu:recurring' => 'main_menu.recurring',
        'menu:settings' => 'main_menu.settings',
        'menu:switch' => 'main_menu.switch_family',
    ];
}
