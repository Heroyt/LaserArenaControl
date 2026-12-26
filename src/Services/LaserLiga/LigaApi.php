<?php

declare(strict_types=1);

/**
 * @author Tomáš Vojík <xvojik00@stud.fit.vutbr.cz>, <vojik@wboy.cz>
 */

namespace App\Services\LaserLiga;

use App\Core\App;
use App\Core\Extensions\LigaApiExtensionInterface;
use App\Core\Info;
use App\Core\Telemetry\Telemetry;
use App\Game\Application\LegacyFormat\LegacyGameData;
use App\GameModels\Game\Game;
use App\GameModels\Vest;
use App\Models\MusicMode;
use App\Services\GuzzleFactory;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use JsonException;
use Lsr\LaserLiga\DataObjects\LigaPlayer\LigaPlayerData;
use Lsr\LaserLiga\DataObjects\LigaSystem;
use Lsr\LaserLiga\DataObjects\Vests\LigaVest;
use Lsr\Logging\Logger;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Serializer\Exception\UnexpectedValueException;
use Symfony\Component\Serializer\Serializer;
use Throwable;

/**
 * Singleton service for handling public API calls
 */
class LigaApi
{
    public static LigaApi $instance;

    public Client $client;
    private Logger $logger;

    private bool $reloadFailed = false;

    /** @var LigaApiExtensionInterface[] */
    private array $extensions;

    public function __construct(
        public string                  $url,
        #[SensitiveParameter]
        public string                  $apiKey,
        private readonly Metrics       $metrics,
        private readonly Serializer    $serializer,
        private readonly GuzzleFactory $guzzleFactory,
    ) {
        $this->logger = Telemetry::logger(LOG_DIR, 'ligaApi');
        $this->makeClient();
    }

    private function makeClient(): void {
        $this->client = $this->guzzleFactory->makeClient($this->url, $this->apiKey);
    }

    /**
     * Take the API URL and key from the settings again.
     *
     * The instance outlives the settings (it is created once per process); a long-lived process (a worker, the
     * scheduler) calls this before it works, so a URL or key saved since is used.
     */
    public function reloadSettings(): void {
        try {
            /** @var string $url */
            $url = Info::read('liga_api_url') ?? '';
            /** @var string $key */
            $key = Info::read('liga_api_key') ?? '';
            if ($url !== $this->url || $key !== $this->apiKey) {
                // The client first: an address it refuses changes nothing.
                $client = $this->guzzleFactory->makeClient($url, $key);
                $this->url = $url;
                $this->apiKey = $key;
                $this->client = $client;
            }
            $this->reloadFailed = false;
        } catch (Throwable $e) {
            // The address and key in use stay; the next call tries again. Logged once until it works.
            if ( ! $this->reloadFailed) {
                $this->logger->warning('Cannot use the saved LaserLiga settings.', ['exception' => $e]);
            }
            $this->reloadFailed = true;
        }
    }

    /**
     * @param  Metrics  $metrics
     * @param  Serializer  $serializer
     * @param  GuzzleFactory  $guzzleFactory
     * @return LigaApi
     */
    public static function getInstance(
        Metrics       $metrics,
        Serializer    $serializer,
        GuzzleFactory $guzzleFactory,
    ): LigaApi {
        if ( ! isset(self::$instance)) {
            /** @var string $url */
            $url = Info::get('liga_api_url', '');
            /** @var string $key */
            $key = Info::get('liga_api_key', '');
            self::$instance = new self($url, $key, $metrics, $serializer, $guzzleFactory);
        }
        return self::$instance;
    }

    /**
     * Send a GET request to the liga API with all necessary settings, headers, etc.
     *
     * @param  string  $path
     * @param  array<string,mixed>|null  $params
     * @param  array<string,mixed>  $config
     *
     * @return ResponseInterface
     * @throws GuzzleException
     */
    public function get(string $path, ?array $params = null, array $config = []): ResponseInterface {
        $this->makeClient();
        if (isset($params)) {
            $config['query'] = $params;
        }
        return $this->client->get($path, $config);
    }

    /**
     * Synchronize games to public API
     *
     * @template G of Game
     * @param  string  $system
     * @param  G[]  $games
     * @param  float|null  $timeout
     * @param  bool  $recreateClient
     *
     * @return bool
     * @post All finished games will be sent to public
     */
    public function syncGames(
        string $system,
        array  $games,
        ?float $timeout = null,
        bool   $recreateClient = false,
    ): bool {
        if ($recreateClient) {
            $this->makeClient();
        }

        foreach ($this->getExtensions() as $extension) {
            $extension->beforeGameSync($system, $games);
        }

        /** @var PlayerProvider $playerProvider */
        $playerProvider = App::getService('playersProvider');

        // Validate each game
        $gamesData = [];
        foreach ($games as $key => $game) {
            if ($game::SYSTEM !== $system) {
                throw new InvalidArgumentException(
                    'Game #' . $key . ' (code: ' . $game->code . ') is not an ' . $system . ' game.',
                );
            }
            // Remove unfinished games
            if ( ! $game->isFinished()) {
                continue;
            }
            // Check assigned users
            try {
                // Assign user objects for each user LaserLiga has for the game
                foreach ($this->getGameUsers($game->code) as $vest => $userData) {
                    $player = $game->getVestPlayer($vest);
                    if (isset($player) && ! isset($player->user)) {
                        $player->user = $playerProvider->getPlayerObjectFromData($userData);
                        // Sync new user
                        if ( ! isset($player->user->id)) {
                            $player->user->save();
                        }
                        $player->save();
                    }
                }
            } catch (GuzzleException | ValidationException) {
            }

            foreach ($this->getExtensions() as $extension) {
                $extension->processGameBeforeSync($game);
            }

            $gamesData[] = $game;
        }

        if ( ! $this->postGames($system, $gamesData, $timeout)) {
            return false;
        }

        foreach ($this->getExtensions() as $extension) {
            $extension->afterGameSync($system, $games);
        }

        return true;
    }

    /**
     * The accounts LaserLiga holds for the players of a game it knows, by vest. Asked before the game is sent, so that
     * a player who registered it there keeps the account.
     *
     * @return array<int|string, LigaPlayerData> Empty when LaserLiga does not answer 200
     *
     * @throws GuzzleException
     * @throws ValidationException
     */
    public function getGameUsers(string $code): array {
        $response = $this->client->get('games/' . $code . '/users');
        if ($response->getStatusCode() !== 200) {
            return [];
        }
        $response->getBody()->rewind();

        /** @var array<int|string, LigaPlayerData> $users */
        $users = $this->serializer->deserialize(
            $response->getBody()->getContents(),
            LigaPlayerData::class . '[]',
            'json',
        );

        return $users;
    }

    /**
     * Send prepared games of one system to LaserLiga's `games`: legacy game models, or games in their JSON
     * ({@see LegacyGameData}).
     *
     * @param list<Game<*, *>>|list<array<string, mixed>> $games
     *
     * @return bool Whether LaserLiga accepted them
     */
    public function postGames(string $system, array $games, ?float $timeout = null): bool {
        // Build a request
        try {
            $this->logger->debug('Syncing ' . count($games) . ' games');
            $config = [
                'body' => $this->serializer->serialize(['system' => $system, 'games' => $games], 'json'),
            ];
            $config['headers']['Content-Type'] = 'application/json';
            $config['headers']['Content-Length'] = strlen($config['body']);
            if (isset($timeout)) {
                $config['timeout'] = $timeout;
            }

            $response = $this->client->post('games', $config);
            $status = $response->getStatusCode();
            if ($status > 299) {
                $response->getBody()->rewind();
                $this->logger->error(
                    'Request failed (' . $status . '): ' . $this->serializer->serialize(
                        $response->getBody()->getContents(),
                        'json',
                    ),
                );
                return false;
            }
        } catch (GuzzleException $e) {
            $this->logger->exception($e);
            return false;
        }

        $this->metrics->add('games_synced', count($games));

        return true;
    }

    /**
     * @return LigaApiExtensionInterface[]
     */
    public function getExtensions(): array {
        if ( ! isset($this->extensions)) {
            /** @var LigaApiExtensionInterface|LigaApiExtensionInterface[]|null $extensions */
            $extensions = App::getServiceByType(LigaApiExtensionInterface::class); // @phpstan-ignore varTag.nativeType
            if ($extensions === null) {
                $extensions = [];
            } else {
                if ( ! is_array($extensions)) {
                    $extensions = [$extensions];
                }
            }
            $this->extensions = $extensions;
        }
        return $this->extensions;
    }

    /**
     * Send a POST request to the liga API with all necessary settings, headers, etc.
     *
     * @param  string  $path
     * @param  array<string,mixed>|object|null  $data
     * @param  array<string,mixed>  $config
     *
     * @return ResponseInterface
     * @throws GuzzleException
     */
    public function post(string $path, array|object|null $data = null, array $config = []): ResponseInterface {
        $this->makeClient();
        if (isset($data)) {
            $config['body'] = $this->serializer->serialize($data, 'json');
            $config['headers']['Content-Type'] = 'application/json';
            $config['headers']['Content-Length'] = strlen($config['body']);
        }
        return $this->client->post($path, $config);
    }

    /**
     * @return bool
     * @throws ValidationException
     */
    public function syncMusicModes(): bool {
        $musicModes = MusicMode::getAll();

        // Sync data
        $data = [];
        foreach ($musicModes as $mode) {
            if ( ! $mode->public) {
                continue;
            }
            $data[] = [
                'id'           => $mode->id,
                'name'         => $mode->name,
                'group'        => $mode->group,
                'order'        => $mode->order,
                'previewStart' => $mode->previewStart,
            ];
        }

        try {
            $config = [
                'body' => $this->serializer->serialize(
                    [
                        'music' => $data,
                    ],
                    'json',
                ),
            ];
            $config['headers']['Content-Type'] = 'application/json';
            $config['headers']['Content-Length'] = strlen($config['body']);
            $response = $this->client->post('music', $config);
            $response->getBody()->rewind();
            $body = $response->getBody()->getContents();
            if ($response->getStatusCode() !== 200) {
                $this->logger->error('Music sync failed: ' . $body);
                return false;
            }

            $ids = array_map(static fn ($data) => $data['id'], $data);
            $config = [
                'body' => $this->serializer->serialize(
                    [
                        'whitelist' => $ids,
                    ],
                    'json',
                ),
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
            ];
            $config['headers']['Content-Length'] = strlen($config['body']);
            $this->client->deleteAsync('music', $config);
            $this->logger->debug('Removing music modes except: ' . implode(',', $ids));

            // Upload files
            foreach ($musicModes as $mode) {
                if ( ! $mode->public) {
                    continue;
                }
                $previewFile = $mode->getPreviewFileName();
                if ( ! file_exists($previewFile)) {
                    $mode->trimMediaToPreview();
                }
                $media = Utils::tryGetContents(Utils::tryFopen($previewFile, 'r'));

                $boundary = uniqid('', true);
                $delimiter = '-------------' . $boundary;

                $fileName = basename($previewFile);
                $files = [['name' => 'media', 'fileName' => $fileName, 'contents' => $media, 'type' => 'audio/mpeg']];

                $icon = $mode->getIcon();
                if ($icon !== null) {
                    $iconMedia = Utils::tryGetContents(Utils::tryFopen($icon->getPath(), 'r'));
                    $files[] = [
                        'name'     => 'icon',
                        'fileName' => basename($icon->getPath()),
                        'contents' => $iconMedia,
                        'type'     => $icon->getMimeType(),
                    ];
                }

                $background = $mode->getBackgroundImage();
                if ($background !== null) {
                    $backgroundMedia = Utils::tryGetContents(Utils::tryFopen($background->getPath(), 'r'));
                    $files[] = [
                        'name'     => 'background',
                        'fileName' => basename($background->getPath()),
                        'contents' => $backgroundMedia,
                        'type'     => $background->getMimeType(),
                    ];
                }

                $post_data = $this->buildDataFiles(
                    $boundary,
                    [],
                    $files,
                );

                $ch = curl_init(trailingSlashIt($this->url) . 'api/music/' . $mode->id . '/upload');
                if ($ch === false) {
                    throw new RuntimeException('CURL init failed');
                }
                curl_setopt_array(
                    $ch,
                    [
                        CURLOPT_POST       => true,
                        CURLOPT_TIMEOUT    => 60,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_POSTFIELDS => $post_data,
                        CURLOPT_HTTPHEADER => [
                            'Authorization: Bearer ' . $this->apiKey,
                            'Content-Type: multipart/form-data; boundary=' . $delimiter,
                            "Content-Length: " . strlen($post_data),
                            "Accept: application/json",
                        ],
                    ],
                );
                $body = curl_exec($ch);
                $info = curl_getinfo($ch);
                $this->logger->debug('Music upload response: ' . $body);
                if ($info['http_code'] !== 200) {
                    $this->logger->error(
                        'Music upload failed: ' . $body . ' ' .
                        $this->serializer->serialize($info, 'json'),
                    );
                    if ($info['http_code'] !== 404) {
                        return false;
                    }
                }
            }
        } catch (GuzzleException $e) {
            $this->logger->error('Api request failed');
            $this->logger->error($e->getMessage());
            $this->logger->debug($e->getTraceAsString());
            return false;
        }
        return true;
    }

    /**
     * @param  string  $boundary
     * @param  array<string,mixed>  $fields
     * @param  array{name:string,fileName:string,contents:string,type:string}[]  $files
     * @return string
     */
    private function buildDataFiles(string $boundary, array $fields, array $files): string {
        $data = '';
        $eol = "\r\n";

        $delimiter = '-------------' . $boundary;

        foreach ($fields as $name => $content) {
            $data .= "--" . $delimiter . $eol
                . 'Content-Disposition: form-data; name="' . $name . "\"" . $eol . $eol
                . $content . $eol;
        }

        foreach ($files as $file) {
            $name = $file['name'];
            $fileName = $file['fileName'];
            $content = $file['contents'];
            $type = $file['type'];
            $data .= "--" . $delimiter . $eol
                . 'Content-Disposition: form-data; name="' . $name . '"; filename="' . $fileName . '"' . $eol
                . 'Content-Type: ' . $type . $eol
                . 'Content-Transfer-Encoding: binary' . $eol;

            $data .= $eol;
            $data .= $content . $eol;
        }
        $data .= "--" . $delimiter . "--" . $eol;

        return $data;
    }

    /**
     * @param  bool  $remake
     *
     * @return Client
     */
    public function getClient(bool $remake = false): Client {
        if ($remake) {
            $this->makeClient();
        }
        return $this->client;
    }

    /**
     * Synchronize all vests to laser liga
     *
     * @param  bool  $recreateClient
     *
     * @return bool
     * @throws GuzzleException
     * @throws JsonException
     * @throws ValidationException
     * @throws Exception
     */
    public function syncVests(bool $recreateClient = false): bool {
        if ($recreateClient) {
            $this->makeClient();
        }

        $vestsAll = Vest::getAll();
        $vests = [];
        foreach ($vestsAll as $vest) {
            $vests[$vest->system->type->value] ??= [];
            $vests[$vest->system->type->value][$vest->vestNum] = $vest;
        }

        // Get updates from laser liga
        $response = $this->get('/api/vests');
        if ($response->getStatusCode() === 200) {
            $response->getBody()->rewind();
            $contents = $response->getBody()->getContents();
            try {
                /** @var LigaVest[] $data */
                $data = $this->serializer->deserialize(
                    $contents,
                    LigaVest::class . '[]',
                    'json',
                );

                foreach ($data as $vestData) {
                    $systemKey = $vestData->system;
                    if ($systemKey instanceof LigaSystem) {
                        $systemKey = $systemKey->type;
                    }
                    if ( ! isset($vests[$systemKey][$vestData->vestNum])) {
                        continue;
                    }
                    $vest = $vests[$systemKey][$vestData->vestNum];
                    if ($vest->updatedAt < $vestData->updatedAt) {
                        $vest->status = $vestData->status;
                        $vest->info = $vestData->info;
                        $vest->save();
                    }
                }
            } catch (UnexpectedValueException $e) {
                $response->getBody()->rewind();
                $this->logger->error(
                    'Failed to parse GET /api/vests response',
                    context: ['response' => $response->getBody()->getContents()],
                );
                $this->logger->exception($e);
            }
        } else {
            $response->getBody()->rewind();
            $this->logger->error(
                'Failed to call GET /api/vests',
                context: [
                    'response' => $response->getBody()
                        ->getContents(),
                ],
            );
        }

        // Send all updates to laser liga
        $response = $this->post('/api/vests', ['vest' => $vestsAll]);
        if ($response->getStatusCode() >= 300) {
            $response->getBody()->rewind();
            $this->logger->error(
                'Failed to call POST /api/vests',
                context: [
                    'response' => $response->getBody()
                        ->getContents(),
                    'request'  => $vestsAll,
                ],
            );
        }
        return $response->getStatusCode() < 300;
    }
}
