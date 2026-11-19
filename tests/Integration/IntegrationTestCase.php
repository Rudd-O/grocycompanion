<?php

declare(strict_types=1);

/**
 * Base class for the integration tests: boots against the live server
 * (in-process) and manages throwaway users.
 */

namespace OCA\GrocyCompanion\Tests\Integration;

use OCA\GrocyCompanion\Controller\GrocyController;
use OCA\GrocyCompanion\Controller\PageController;
use OCA\GrocyCompanion\Controller\SettingsController;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

abstract class IntegrationTestCase extends TestCase {
    /** @var IUser[] scratch users created by this test, deleted in tearDown */
    protected array $scratchUsers = [];

    protected function setUp(): void {
        parent::setUp();
        if (!GI_SERVER_AVAILABLE) {
            $this->markTestSkipped('No Nextcloud server available (set NC_SERVER_ROOT or run inside the server container).');
        }
        gi_boot_app();
        gi_reset_initial_states();
    }

    protected function tearDown(): void {
        foreach (array_reverse($this->scratchUsers) as $user) {
            try {
                gi_delete_user($user);
            } catch (\Throwable $e) {
                // A cleanup failure must not fail the test; the user is
                // throwaway and the session is per-process.
            }
        }
        $this->scratchUsers = [];
        parent::tearDown();
    }

    /**
     * Create + log in a throwaway user (it becomes the current session user).
     */
    protected function scratchUser(string $tag = ''): IUser {
        $user = gi_scratch_user('gi_it' . $tag . '_');
        $this->scratchUsers[] = $user;
        return $user;
    }

    /**
     * The uid currently logged in (the last scratchUser() call).
     */
    protected function loggedInUid(): string {
        $user = gi_server()->get(IUserSession::class)->getUser();
        if ($user === null) {
            $this->fail('expected a logged-in user');
        }
        return $user->getUID();
    }

    /**
     * Resolve a controller from the live server container.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    protected function controller(string $class): object {
        return gi_server()->get($class);
    }

    protected function grocyController(): GrocyController {
        return $this->controller(GrocyController::class);
    }

    protected function settingsController(): SettingsController {
        return $this->controller(SettingsController::class);
    }

    protected function pageController(): PageController {
        return $this->controller(PageController::class);
    }
}
