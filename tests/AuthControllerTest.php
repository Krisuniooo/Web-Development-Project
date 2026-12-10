<?php

declare(strict_types=1);

namespace Tests;

use App\Controller\AuthController;

/** Whether a return from Discord or Twitch belongs to a login started in this browser. */
final class AuthControllerTest extends TestCase
{
    private const SAVED = ['value' => 'a1b2c3d4', 'provider' => 'discord', 'purpose' => 'login'];

    public function testStateSavedForThisPlatformIsAccepted(): void
    {
        $this->assertSame(true, AuthController::stateMatches(self::SAVED, 'a1b2c3d4', 'discord'));
    }

    public function testOtherStateIsRefused(): void
    {
        $this->assertSame(false, AuthController::stateMatches(self::SAVED, 'ffffffff', 'discord'));
        $this->assertSame(false, AuthController::stateMatches(self::SAVED, '', 'discord'));
        // a state sent as a list, as ?state[]=... would make it
        $this->assertSame(false, AuthController::stateMatches(self::SAVED, ['a1b2c3d4'], 'discord'));
        $this->assertSame(false, AuthController::stateMatches(self::SAVED, null, 'discord'));
    }

    public function testStateOfALoginWithAnotherPlatformIsRefused(): void
    {
        // a step started with Discord cannot be finished by Twitch's callback
        $this->assertSame(false, AuthController::stateMatches(self::SAVED, 'a1b2c3d4', 'twitch'));
    }

    public function testReturnWithoutALoginStartedInThisBrowserIsRefused(): void
    {
        // the session of a victim sent a link to the callback holds no step at all
        $this->assertSame(false, AuthController::stateMatches(null, 'a1b2c3d4', 'discord'));
        $this->assertSame(false, AuthController::stateMatches('a1b2c3d4', 'a1b2c3d4', 'discord'));
        $this->assertSame(false, AuthController::stateMatches(['provider' => 'discord'], 'a1b2c3d4', 'discord'));
    }
}
