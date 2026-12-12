<?php

declare(strict_types=1);

namespace Tests\Unit\View;

use App\View\ViewFactory;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\TestCase;

#[BackupGlobals(true)]
final class OidcLoginPageTest extends TestCase
{
    public function testProviderButtonsSubmitAnUncheckedOptInInTheSameForm(): void
    {
        $html = $this->render(true);

        self::assertStringContainsString('<form method="post" action="/auth/login">', $html);
        self::assertStringContainsString('name="_csrf"', $html);
        self::assertStringContainsString('name="next" value="/account"', $html);
        self::assertStringContainsString('name="provider" value="github"', $html);
        self::assertStringContainsString('name="provider" value="google"', $html);
        self::assertStringContainsString('Mémoriser la connexion', $html);
        self::assertMatchesRegularExpression('/<input type="checkbox" name="remember_login" value="1" autocomplete="off">/', $html);
    }

    public function testRememberLoginIsHiddenOnHttp(): void
    {
        $html = $this->render(false);

        self::assertStringContainsString('name="provider" value="github"', $html);
        self::assertStringNotContainsString('name="remember_login"', $html);
    }

    private function render(bool $showRemember): string
    {
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $view = ViewFactory::create(\dirname(__DIR__, 3) . '/app/templates', 'fr');

        return $view->render('login-oidc', [
            'next' => '/account',
            'providers' => [
                ['key' => 'github', 'label' => 'GitHub'],
                ['key' => 'google', 'label' => 'Google'],
            ],
            'showRemember' => $showRemember,
            'available' => ['fr', 'en'],
        ]);
    }
}
