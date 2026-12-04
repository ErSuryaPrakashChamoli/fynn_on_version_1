<?php

namespace Tests\Feature;

use Filament\Facades\Filament;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Filament replaces a failed Livewire request with a generic "Error while
 * loading page" toast whenever debug mode is off.
 *
 * For a 419 that toast is a dead end: the tab's CSRF token died with its
 * session (idle timeout, or a logout from another tab), so every later
 * click fails the same way. 419s are therefore handed back to Livewire,
 * whose own handler offers the refresh that reaches the login page.
 */
class PanelErrorNotificationsTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function panels(): array
    {
        return [
            'admin panel' => ['admin'],
            'demo panel' => ['demo'],
        ];
    }

    #[DataProvider('panels')]
    public function test_an_expired_session_is_left_to_livewire_instead_of_the_generic_toast(string $panelId): void
    {
        $notifications = Filament::getPanel($panelId)->getErrorNotifications();

        $this->assertArrayHasKey(419, $notifications);
        $this->assertTrue($notifications[419]['isDisabled']);
    }

    #[DataProvider('panels')]
    public function test_other_failed_requests_still_show_the_error_toast(string $panelId): void
    {
        $notifications = Filament::getPanel($panelId)->getErrorNotifications();

        $this->assertArrayHasKey('', $notifications);
        $this->assertFalse($notifications['']['isDisabled']);
        $this->assertFalse($notifications['']['isHidden']);
        $this->assertSame('Error while loading page', $notifications['']['title']);
    }
}
