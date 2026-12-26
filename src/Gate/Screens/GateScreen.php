<?php

declare(strict_types=1);

namespace App\Gate\Screens;

use App\Core\App;
use App\Game\Application\View\GameView;
use App\GameModels\Game\Game;
use App\Gate\Logic\CustomEventDto;
use App\Gate\Logic\ScreenTriggerType;
use JsonException;
use Lsr\Core\Controllers\TemplateParameters;
use Lsr\Core\Requests\Response;
use Lsr\Core\Templating\Latte;
use Lsr\Exceptions\TemplateDoesNotExistException;
use Psr\Http\Message\ResponseInterface;

/**
 * Abstract interface for all gate screens to inherit from.
 */
abstract class GateScreen
{
    /** @var string[] */
    protected array $systems = [];

    /** @phpstan-ignore missingType.generics */
    protected Game|GameView|null $game = null;

    /** @var array<string,mixed>|TemplateParameters */
    protected array|TemplateParameters $params = [];

    protected int $reloadTime = -1;

    protected ?ScreenTriggerType $trigger = null;

    protected ?CustomEventDto $triggerEvent = null;

    public function __construct(protected readonly Latte $latte) {
    }

    /**
     * Get screen name
     *
     * @return string
     */
    abstract public static function getName(): string;

    /**
     * get screen description
     *
     * @return string
     */
    public static function getDescription(): string {
        return '';
    }

    /**
     * Get screen group
     *
     * @return string
     */
    public static function getGroup(): string {
        return '';
    }

    /**
     * Get the key that this screen is registered in the DI container
     *
     * @return string
     */
    abstract public static function getDiKey(): string;

    /**
     * Whether the screen has what it cannot be shown without (a timer its screens, cameras their streams).
     *
     * @return bool
     */
    public function isConfigured(): bool {
        return true;
    }

    /**
     * Checks if this screen should be active under the current conditions.
     *
     * @return bool
     */
    public function isActive(): bool {
        if ( ! $this->isConfigured()) {
            return false;
        }
        if ($this instanceof ReloadTimerInterface) {
            $timer = $this->getReloadTimer();
            return ! isset($timer) || $timer > 0;
        }
        return true;
    }

    /**
     * Show the screen
     *
     * @return ResponseInterface Response containing the screen view
     */
    abstract public function run(): ResponseInterface;

    /**
     * @param string[] $systems
     *
     * @return $this
     */
    public function setSystems(array $systems): GateScreen {
        $this->systems = $systems;
        return $this;
    }

    /**
     * @return Game|GameView|null
     * @phpstan-ignore missingType.generics
     */
    public function getGame(): Game|GameView|null {
        return $this->game;
    }

    /**
     * @return $this
     * @phpstan-ignore missingType.generics
     */
    public function setGame(Game|GameView|null $game): GateScreen {
        $this->game = $game;
        return $this;
    }

    /**
     * @param array<string,mixed>|TemplateParameters $params
     * @return $this
     */
    public function setParams(array|TemplateParameters $params): GateScreen {
        $this->params = $params;
        return $this;
    }

    public function setTriggerEvent(?CustomEventDto $triggerEvent): GateScreen {
        $this->triggerEvent = $triggerEvent;
        return $this;
    }

    /**
     * The hash a screen is told apart by: the gate swaps a screen only when it differs. It takes all the screen draws
     * (the language of its texts is added here) and nothing that changes by itself with a load, as a time of now or a
     * random number would: the screen would be swapped again and again.
     *
     * @throws JsonException
     */
    protected function screenHash(mixed ...$drawn): string {
        return md5(json_encode(
            [App::getInstance()->translations->getLangId(), ...$drawn],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }

    /**
     * @param string $template
     * @param array<string,mixed> $params
     *
     * @return ResponseInterface
     * @throws TemplateDoesNotExistException
     */
    protected function view(string $template, array $params): ResponseInterface {
        if ($this instanceof ReloadTimerInterface && $this->reloadTime <= 0) {
            $this->setReloadTime($this->getReloadTimer() ?? -1);
        }

        // Merge parameters
        $this->params['addJs'] = empty($this->params['addJs']) ? ['gate/defaultScreen.js'] : $this->params['addJs'];
        $this->params['reloadTimer'] = $this->reloadTime;
        foreach ($params as $key => $value) {
            if (isset($this->params[$key]) && is_array($this->params[$key]) && is_array($value)) {
                $this->params[$key] = array_merge($this->params[$key], $value);
                continue;
            }
            $this->params[$key] = $value;
        }

        $response = $this
            ->respond(
                $this->latte
                    ->viewToString(
                        $template,
                        $this->params,
                    ),
            )
            ->withHeader('Content-Type', 'text/html')
            /** @phpstan-ignore nullsafe.neverNull */
            ->withHeader('X-Trigger', $this->getTrigger()?->value ?? 'null')
            ->withHeader('X-Systems', implode(',', $this->systems));
        if ($this->reloadTime > 0) {
            return $response->withHeader('X-Reload-Time', (string)$this->reloadTime);
        }
        if (isset($this->triggerEvent)) {
            $now = time();
            $response = $response
                ->withHeader('X-Event', $this->triggerEvent->event)
                ->withHeader('X-Now', (string)$now)
                ->withHeader('X-Event-Time', (string)$this->triggerEvent->time);
            if ($now < $this->triggerEvent->time) {
                return $response->withHeader('X-Reload-Time', (string)($this->triggerEvent->time - $now));
            }
        }
        return $response;
    }

    public function setReloadTime(?int $reloadTime): GateScreen {
        $this->reloadTime = $reloadTime ?? -1;
        return $this;
    }

    /**
     * @param string|array<string, mixed>|object $data
     * @param int $code
     * @param string[] $headers
     *
     * @return ResponseInterface
     */
    protected function respond(
        string|array|object $data,
        int                 $code = 200,
        array               $headers = [],
    ): ResponseInterface {
        $response = new Response(new \Nyholm\Psr7\Response($code, $headers));

        if (is_string($data)) {
            return $response->withStringBody($data);
        }

        return $response->withJsonBody($data);
    }

    public function getTrigger(): ?ScreenTriggerType {
        return $this->trigger;
    }

    public function setTrigger(ScreenTriggerType $trigger): static {
        $this->trigger = $trigger;
        return $this;
    }
}
