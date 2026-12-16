<?php

declare(strict_types=1);

namespace App\Core;

use Lsr\Interfaces\RequestInterface;
use Lsr\Interfaces\SessionInterface;

/**
 * Errors and notices that `App::redirect($to, $request)` passes to the next request.
 *
 * lsr/core 0.3 flashes the whole previous request (`serialize($from)`) under `fromRequest`, but restores it only when
 * it creates the request itself (`App::getRequest()`). The RoadRunner worker sets the request with `setRequest()`, so
 * the restore never ran, and the flash was never consumed. lsr/core 0.7.4 has the same fix as
 * `Lsr\Core\PreviousRequestState::restoreFromSession()`; drop this class when LAC moves to it.
 */
final class PreviousRequestState
{
    public const string FLASH_KEY = 'fromRequest';

    /**
     * Restore the previous request's pass errors and notices into the current request, once.
     */
    public static function restoreFromSession(SessionInterface $session, RequestInterface $request): void {
        $state = $session->getFlash(self::FLASH_KEY);
        if ($state === null) {
            return;
        }
        // Consume first: the state belongs to exactly one following request, even if it cannot be restored.
        $session->flash(self::FLASH_KEY, null);
        if ( ! is_string($state)) {
            return;
        }
        $previous = unserialize($state, ['allowed_classes' => true]);
        if ($previous instanceof RequestInterface) {
            $request->setPreviousRequest($previous);
        }
    }
}
