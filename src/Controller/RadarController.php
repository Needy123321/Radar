<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class RadarController extends AbstractController
{
    private const CACHE_TTL = 4;
    private const PROVIDER_COOLDOWN = 300;
    private const MAX_HISTORY_FRAMES = 120;
    private const SEARCH_RADIUS_NM = 250;
    private const MAX_POS_AGE_SEC = 60.0;

    private function sub(float|int $a, float|int $b): float
    {
        return (float)$a - (float)$b;
    }

    private function mul(float|int $a, float|int $b): float
    {
        return (float)$a * (float)$b;
    }

    private function projectPosition(float $lat, float $lon, float $trackDeg, int $speedKmh, float $seconds): array
    {
        if ($seconds <= 0.2 || $speedKmh < 40) {
            return [$lat, $lon];
        }
        $distMeters = $this->mul($speedKmh / 3.6, $seconds);
        $trackRad = deg2rad($trackDeg);
        $latRad = deg2rad($lat);
        $newLat = $lat + ($this->mul($distMeters, cos($trackRad)) / 111320.0);
        $newLon = $lon + ($this->mul($distMeters, sin($trackRad)) / $this->mul(111320.0, max(0.15, abs(cos($latRad)))));

        return [round($newLat, 5), round($newLon, 5)];
    }

    #[Route('/', name: 'app_home')]
    public function home(): Response
    {
        return $this->redirectToRoute('app_radar');
    }

    #[Route('/radar', name: 'app_radar')]
    public function index(): Response
    {
        $response = $this->render('radar/index.html.twig');
        $response->headers->set(
            'Cache-Control',
            'no-store, no-cache, must-revalidate, max-age=0'
        );

        return $response;
    }

    #[Route('/api/planes', name: 'api_planes')]
    public function getPlanes(Request $request): JsonResponse
    {
        $centerLat = (float)$request->query->get('lat', 43.3664995);
        $centerLon = (float)$request->query->get('lon', 24.6621337);
        $force = $request->query->getBoolean('force', false);

        if (
            !is_finite($centerLat) ||
            !is_finite($centerLon) ||
            $centerLat < -90 || $centerLat > 90 ||
            $centerLon < -180 || $centerLon > 180
        ) {
            return new JsonResponse(['error' => 'Invalid coordinates'], 400);
        }

        $locKey = round($centerLat, 2) . '_' . round($centerLon, 2);
        $cacheDir = sys_get_temp_dir();
        $cacheFile = $cacheDir . '/radar_live_buffer_' . $locKey . '.json';
        $quotaCacheFile = $cacheDir . '/radar_quota_planes_' . $locKey . '.json';
        $lockFile = $cacheDir . '/radar_live_' . $locKey . '.lock';
        $now = time();

        if (
            !$force &&
            is_file($cacheFile) &&
            $this->sub($now, (int)@filemtime($cacheFile)) < self::CACHE_TTL
        ) {
            $cached = @file_get_contents($cacheFile);
            $decoded = is_string($cached) ? json_decode($cached, true) : null;

            if (is_array($decoded)) {
                return new JsonResponse($decoded);
            }
        }

        $lockFp = @fopen($lockFile, 'c+');
        $gotLock = $lockFp && @flock($lockFp, LOCK_EX | LOCK_NB);

        if (!$gotLock) {
            if ($lockFp) {
                @fclose($lockFp);
            }

            $cached = is_file($cacheFile) ? @file_get_contents($cacheFile) : false;
            $decoded = is_string($cached) ? json_decode($cached, true) : null;

            return new JsonResponse(is_array($decoded) ? $decoded : []);
        }

        try {
            $planesMap = [];
            $providerNamesWithData = [];

            $bsLat = 43.30;
            $bsLon = 34.00;
            $fr24Headers = [
                'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                'Accept: application/json, text/javascript, */*; q=0.01',
                'Origin: https://www.flightradar24.com',
                'Referer: https://www.flightradar24.com/',
            ];

            $adsbProviders = [
                [
                    'name' => 'cf-worker-mil',
                    'base' => 'cf-worker-mil',
                    'url'  => 'https://ais.asem4o.workers.dev/mil',
                    'mil'  => true,
                ],
                [
                    'name' => 'cf-worker-civil',
                    'base' => 'cf-worker-civil',
                    'url'  => sprintf('https://ais.asem4o.workers.dev/civil?lat=%.2f&lon=%.2f', $centerLat, $centerLon),
                    'mil'  => false,
                ],
                [
                    'name' => 'intelsky-mil',
                    'base' => 'intelsky-mil',
                    'url'  => 'https://intelsky.org/api/',
                    'mil'  => true,
                ],
                [
                    'name' => 'adsb.lol',
                    'base' => 'adsb.lol',
                    'url'  => sprintf('https://api.adsb.lol/v2/point/%.2f/%.2f/250', $centerLat, $centerLon),
                    'mil'  => false,
                ],
                [
                    'name' => 'adsb.lol-mil',
                    'base' => 'adsb.lol-mil',
                    'url'  => 'https://api.adsb.lol/v2/mil',
                    'mil'  => true,
                ],
                [
                    'name'    => 'fr24-balkans',
                    'base'    => 'fr24-balkans',
                    'url'     => $this->buildFr24Url($centerLat, $centerLon),
                    'mil'     => false,
                    'headers' => $fr24Headers,
                ],
                [
                    'name'    => 'fr24-blacksea',
                    'base'    => 'fr24-blacksea',
                    'url'     => $this->buildFr24Url($bsLat, $bsLon),
                    'mil'     => false,
                    'headers' => $fr24Headers,
                ],
                [
                    'name'      => 'airnav',
                    'base'      => 'airnav',
                    'url'       => 'https://live.airnavradar.com/Flights/GetFlights',
                    'mil'       => false,
                    'post_body' => $this->buildAirNavRequest(46.80, 40.50, 21.50, 41.80),
                    'headers'   => [
                        'Content-Type: application/grpc-web+proto',
                        'X-Grpc-Web: 1',
                        'Accept: */*',
                        'Origin: https://www.airnavradar.com',
                        'Referer: https://www.airnavradar.com/',
                        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                    ],
                ],
                [
                    'name'    => 'planefinder',
                    'base'    => 'planefinder',
                    'url'     => 'https://data-live-cloud.planefinder.net/api/v5/aircraft/live/all/' . $now,
                    'mil'     => false,
                    'timeout' => 7,
                    'headers' => [
                        'Accept: */*',
                        'Origin: https://planefinder.net',
                        'Referer: https://planefinder.net/',
                        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36 Edg/158.0.0.0',
                    ],
                ],
            ];

            // 2. FlyItalyADS-B
            $flyItalyKey = $_ENV['FLYITALYADSB_API_KEY']
                ?? $_SERVER['FLYITALYADSB_API_KEY']
                ?? getenv('FLYITALYADSB_API_KEY')
                ?: '';

            $flyItalyKey = trim((string)$flyItalyKey, " \t\n\r\0\x0B\"'");

            if ($flyItalyKey !== '') {
                $flyHeaders = [
                    'X-Api-Key: ' . $flyItalyKey,
                    'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                    'Accept: application/json',
                ];

                if ($force || ($now % 16) < self::CACHE_TTL) {
                    $adsbProviders[] = [
                        'name' => 'adsb.fi-mil',
                        'base' => 'adsb.fi-mil',
                        'url'  => 'https://opendata.adsb.fi/api/v2/mil',
                        'mil'  => true,
                    ];
                }

                if ($force || ($now % 40) < self::CACHE_TTL) {
                    $adsbProviders[] = [
                        'name' => 'flyitaly-mil',
                        'base' => 'flyitaly-mil',
                        'url' => 'https://api.flyitalyadsb.com/v2/mil',
                        'mil' => true,
                        'headers' => $flyHeaders,
                    ];
                }
            }

            // 3. OpenSky Network
            $openSkyClientId = $_ENV['OPEN_SKY_CLIENT_ID']
                ?? $_SERVER['OPEN_SKY_CLIENT_ID']
                ?? getenv('OPEN_SKY_CLIENT_ID')
                ?: '';

            $openSkyClientSecret = $_ENV['OPEN_SKY_CLIENT_SECRET']
                ?? $_SERVER['OPEN_SKY_CLIENT_SECRET']
                ?? getenv('OPEN_SKY_CLIENT_SECRET')
                ?: '';

            $openSkyClientId = trim((string)$openSkyClientId);
            $openSkyClientSecret = trim((string)$openSkyClientSecret);

            if ($openSkyClientId !== '' && $openSkyClientSecret !== '' && ($force || ($now % 28) < self::CACHE_TTL)) {
                $tokenFile = $cacheDir . '/radar_opensky_token.json';
                $openSkyToken = '';

                if (is_file($tokenFile)) {
                    $cachedToken = json_decode((string)@file_get_contents($tokenFile), true);
                    if (
                        is_array($cachedToken) &&
                        !empty($cachedToken['access_token']) &&
                        (int)($cachedToken['expires_at'] ?? 0) > time() + 60
                    ) {
                        $openSkyToken = $cachedToken['access_token'];
                    }
                }

                if ($openSkyToken === '') {
                    $tokenCh = curl_init(
                        'https://auth.opensky-network.org/auth/realms/opensky-network/protocol/openid-connect/token'
                    );

                    curl_setopt_array($tokenCh, [
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => http_build_query([
                            'grant_type' => 'client_credentials',
                            'client_id' => $openSkyClientId,
                            'client_secret' => $openSkyClientSecret,
                        ]),
                        CURLOPT_HTTPHEADER => [
                            'Content-Type: application/x-www-form-urlencoded',
                            'Accept: application/json',
                        ],
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_CONNECTTIMEOUT => 3,
                        CURLOPT_TIMEOUT => 3,
                    ]);

                    $tokenBody = curl_exec($tokenCh);
                    $tokenCode = (int)curl_getinfo($tokenCh, CURLINFO_HTTP_CODE);
                    $tokenError = curl_error($tokenCh);
                    curl_close($tokenCh);

                    $tokenData = json_decode(is_string($tokenBody) ? $tokenBody : '', true);

                    if ($tokenCode === 200 && is_array($tokenData) && !empty($tokenData['access_token'])) {
                        $openSkyToken = $tokenData['access_token'];
                        $expiresIn = (int)($tokenData['expires_in'] ?? 1800);

                        @file_put_contents(
                            $tokenFile,
                            json_encode([
                                'access_token' => $openSkyToken,
                                'expires_at' => (int)$this->sub(time() + $expiresIn, 60),
                            ]),
                            LOCK_EX
                        );

                        error_log('[RADAR PROVIDER] OpenSky OAuth TOKEN REFRESHED');
                    } else {
                        error_log('[RADAR PROVIDER] OpenSky TOKEN ERROR HTTP=' . $tokenCode . ' ' . $tokenError);
                    }
                }

                if ($openSkyToken !== '') {
                    $adsbProviders[] = [
                        'name' => 'opensky',
                        'base' => 'opensky',
                        'url' => $this->buildOpenSkyUrl($centerLat, $centerLon, self::SEARCH_RADIUS_NM),
                        'mil' => false,
                        'headers' => [
                            'Authorization: Bearer ' . $openSkyToken,
                            'Accept: application/json',
                            'User-Agent: MilitaryRadar/1.0',
                        ],
                    ];
                }
            }

            // 3.5. AvioADSB Military
            if ($force || ($now % 900) < self::CACHE_TTL) {
                $adsbProviders[] = [
                    'name' => 'avioadsb-mil',
                    'base' => 'avioadsb-mil',
                    'url' => 'https://avioadsb.org/v1/mil',
                    'mil' => true,
                ];
            }

            // 4. Паралелно извличане на всички активни потоци
            $responses = $this->curlFetchMany($adsbProviders);

            foreach ($adsbProviders as $provider) {
                $name = $provider['name'];
                $base = $provider['base'];

                if ($this->providerIsCoolingDown($base)) {
                    error_log(sprintf('[RADAR PROVIDER] %s STATUS=COOLDOWN', $name));
                    continue;
                }

                $res = $responses[$name] ?? ['code' => 0, 'body' => '', 'error' => 'No response', 'time_ms' => 0];
                $httpCode = (int)($res['code'] ?? 0);
                $error = (string)($res['error'] ?? '');

                if (in_array($httpCode, [403, 429], true)) {
                    $this->putProviderInCooldown($base);
                    error_log(sprintf('[RADAR PROVIDER] %s HTTP=%d STATUS=COOLDOWN', $name, $httpCode));
                    continue;
                }

                if ($httpCode !== 200 || ($res['body'] ?? '') === '') {
                    error_log(sprintf('[RADAR PROVIDER] %s HTTP=%d ERROR=%s', $name, $httpCode, $error));
                    continue;
                }

                if ($name === 'airnav') {
                    $before = count($planesMap);
                    $rawCount = $this->parseAirNavGrpcResponse($res['body'], $planesMap, $centerLat, $centerLon);
                    $added = (int)$this->sub(count($planesMap), $before);

                    error_log(sprintf(
                        '[RADAR PROVIDER] %s HTTP=%d RAW=%d NEW=%d TIME=%dms',
                        $name,
                        $httpCode,
                        $rawCount,
                        $added,
                        (int)($res['time_ms'] ?? 0)
                    ));

                    if ($added > 0) {
                        $providerNamesWithData[] = $name;
                    }
                    continue;
                }

                if ($name === 'planefinder') {
                    $before = count($planesMap);
                    $rawCount = $this->parsePlaneFinderProtobuf($res['body'], $planesMap, $centerLat, $centerLon);
                    $added = (int)$this->sub(count($planesMap), $before);

                    error_log(sprintf(
                        '[RADAR PROVIDER] %s HTTP=%d RAW=%d NEW=%d TIME=%dms',
                        $name,
                        $httpCode,
                        $rawCount,
                        $added,
                        (int)($res['time_ms'] ?? 0)
                    ));

                    if ($added > 0) {
                        $providerNamesWithData[] = $name;
                    }
                    continue;
                }

                $data = json_decode($res['body'], true);
                if (!is_array($data)) {
                    error_log(sprintf('[RADAR PROVIDER] %s HTTP=200 ERROR=INVALID_JSON', $name));
                    continue;
                }

                $before = count($planesMap);

                if (str_starts_with($name, 'fr24-')) {
                    $rawCount = count($data);
                    $this->parseFr24Data($data, $planesMap, $centerLat, $centerLon);
                } elseif ($name === 'opensky' || isset($data['states'])) {
                    $states = is_array($data['states'] ?? null) ? $data['states'] : [];
                    $rawCount = count($states);
                    if ($rawCount > 0) {
                        $this->parseOpenSkyList($states, $planesMap, $centerLat, $centerLon);
                    }
                } else {
                    $list = $data['ac'] ?? $data['aircraft'] ?? [];
                    if (!is_array($list)) {
                        $list = [];
                    }
                    $rawCount = count($list);
                    if ($rawCount > 0) {
                        $this->parseAdsbV2List(
                            $list,
                            $planesMap,
                            $centerLat,
                            $centerLon,
                            (bool)$provider['mil'],
                            $name
                        );
                    }
                }

                $added = (int)$this->sub(count($planesMap), $before);

                error_log(sprintf(
                    '[RADAR PROVIDER] %s HTTP=%d RAW=%d NEW=%d TIME=%dms',
                    $name,
                    $httpCode,
                    $rawCount,
                    $added,
                    (int)($res['time_ms'] ?? 0)
                ));

                if ($added > 0) {
                    $providerNamesWithData[] = $name;
                }
            }

            // 5. Запазване и сливане на самолетите между ротациите
            $quotaPlanesBuffer = [];
            if (is_file($quotaCacheFile) && $this->sub($now, (int) @filemtime($quotaCacheFile)) < 90) {
                $rawQuota = @file_get_contents($quotaCacheFile);
                $decodedQuota = is_string($rawQuota) ? json_decode($rawQuota, true) : null;
                if (is_array($decodedQuota)) {
                    $quotaPlanesBuffer = $decodedQuota;
                }
            }

            $bufferedSources = [
                'cf-worker-mil',
                'cf-worker-civil',
                'airnav',
                'planefinder',
                'adsb.fi',
                'adsb.fi-blacksea',
                'adsb.fi-mil',
                'adsb.lol',
                'adsb.lol-mil',
                'adsb.lol-ladd',
                'opensky',
                'flyitaly',
                'flyitaly-mil',
                'avioadsb-mil',
            ];

            foreach ($planesMap as $id => $p) {
                $src = $p['_source'] ?? '';
                if (in_array($src, $bufferedSources, true)) {
                    $p['_bufferedAt'] = $now;
                    $quotaPlanesBuffer[$id] = $p;
                }
            }

            $restoredCount = 0;
            foreach ($quotaPlanesBuffer as $id => $qp) {
                if ($this->sub($now, (int) ($qp['_bufferedAt'] ?? $now)) > 60) {
                    unset($quotaPlanesBuffer[$id]);
                    continue;
                }
                if (!isset($planesMap[$id])) {
                    $elapsed = $this->sub($now, (int)($qp['_bufferedAt'] ?? $now));
                    if ($elapsed > 0 && $elapsed <= 60 && (int)($qp['speed'] ?? 0) > 40) {
                        [$qp['lat'], $qp['lon']] = $this->projectPosition(
                            (float)$qp['lat'],
                            (float)$qp['lon'],
                            (float)($qp['track'] ?? 0),
                            (int)$qp['speed'],
                            $elapsed
                        );
                    }
                    $planesMap[$id] = $qp;
                    $restoredCount++;
                } elseif (
                    str_contains((string) ($planesMap[$id]['callsign'] ?? ''), '[MODE-S]') &&
                    !str_contains((string) ($qp['callsign'] ?? ''), '[MODE-S]')
                ) {
                    $qp['isMilitary'] = !empty($planesMap[$id]['isMilitary']) || !empty($qp['isMilitary']);
                    $planesMap[$id] = $qp;
                }
            }
            if ($restoredCount > 0) {
                $providerNamesWithData[] = 'quota-cache';
            }

            @file_put_contents($quotaCacheFile, json_encode($quotaPlanesBuffer, JSON_UNESCAPED_UNICODE), LOCK_EX);

            // 5.5. Изчистване на „замръзнали“ фантоми
            $frozenTrackFile = $cacheDir . '/radar_frozen_check.json';
            $frozenState = is_file($frozenTrackFile)
                ? (json_decode((string)@file_get_contents($frozenTrackFile), true) ?: [])
                : [];

            foreach ($frozenState as $fId => $fData) {
                if ($this->sub($now, (int)($fData['lastSeen'] ?? $now)) > 900) {
                    unset($frozenState[$fId]);
                }
            }

            foreach ($planesMap as $id => $p) {
                $rLat = $p['_rawLat'] ?? round((float)$p['lat'], 4);
                $rLon = $p['_rawLon'] ?? round((float)$p['lon'], 4);
                $trk  = (int)round((float)($p['track'] ?? 0));
                $spd  = (int)($p['speed'] ?? 0);
                $age  = (float)($p['age'] ?? 999.0);
                $isMil = !empty($p['isMilitary']);

                // Ако е военен и реално излъчва пресен сигнал (< 60 сек) — не го пипаме
                if ($isMil && $age < 60.0) {
                    $frozenState[$id] = ['sig' => '', 'since' => $now, 'lastSeen' => $now];
                    continue;
                }

                $posSig = $rLat . '_' . $rLon . '_' . (int)($p['altitude'] ?? 0) . '_' . $trk . '_' . $spd;
                $prevEntry = $frozenState[$id] ?? null;

                if (is_array($prevEntry) && ($prevEntry['sig'] ?? '') === $posSig) {
                    $stuckSince = (int)($prevEntry['since'] ?? $now);
                    $frozenState[$id] = [
                        'sig'      => $posSig,
                        'since'    => $stuckSince,
                        'lastSeen' => $now,
                    ];

                    $maxStuckSec = (($p['_source'] ?? '') === 'intelsky-mil') ? 180 : ($isMil ? 900 : 600);
                    if ($this->sub($now, $stuckSince) > $maxStuckSec) {
                        unset($planesMap[$id]);
                    }
                } else {
                    $frozenState[$id] = [
                        'sig'      => $posSig,
                        'since'    => $now,
                        'lastSeen' => $now,
                    ];
                }
            }
            @file_put_contents($frozenTrackFile, json_encode($frozenState), LOCK_EX);

            foreach ($planesMap as &$plane) {
                unset($plane['_source'], $plane['_bufferedAt'], $plane['_rawLat'], $plane['_rawLon']);
            }
            unset($plane);
            $finalPlanes = array_values($planesMap);

            if ($finalPlanes === []) {
                $old = is_file($cacheFile) ? @file_get_contents($cacheFile) : false;
                $decoded = is_string($old) ? json_decode($old, true) : null;

                if (is_array($decoded) && $decoded !== []) {
                    return new JsonResponse($decoded);
                }

                return new JsonResponse([]);
            }

            usort($finalPlanes, static fn(array $a, array $b): int => strcmp($a['id'] ?? '', $b['id'] ?? ''));

            $jsonPayload = json_encode(
                $finalPlanes,
                JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );

            if (is_string($jsonPayload)) {
                @file_put_contents($cacheFile, $jsonPayload, LOCK_EX);
            }

            $this->appendHistorySnapshot($cacheDir, $now, $finalPlanes);

            error_log(sprintf(
                '[RADAR] FINAL AIRCRAFT=%d SOURCES=%s',
                count($finalPlanes),
                implode(',', array_unique($providerNamesWithData))
            ));

            return new JsonResponse($finalPlanes);
        } finally {
            if ($lockFp) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    #[Route('/api/history', name: 'api_history')]
    public function getHistory(Request $request): JsonResponse
    {
        $cacheDir = sys_get_temp_dir();
        $indexFile = $cacheDir . '/radar_history_index.json';

        $legacyHugeFile = $cacheDir . '/radar_history_ring.json';
        if (is_file($legacyHugeFile)) {
            @unlink($legacyHugeFile);
        }

        if (!is_file($indexFile)) {
            return new JsonResponse(['timestamps' => [], 'planes' => [], 'total' => 0]);
        }

        $rawIndex = @file_get_contents($indexFile);
        $indexData = is_string($rawIndex) ? json_decode($rawIndex, true) : [];

        if (!is_array($indexData) || $indexData === []) {
            return new JsonResponse(['timestamps' => [], 'planes' => [], 'total' => 0]);
        }

        $frameIndex = $request->query->get('index');

        if ($frameIndex !== null) {
            $idx = (int)$frameIndex;
            if (isset($indexData[$idx])) {
                $slotNum = (int)($indexData[$idx]['slot'] ?? -1);
                $ts = (int)($indexData[$idx]['ts'] ?? 0);
                $slotFile = $cacheDir . '/radar_hist_slot_' . $slotNum . '.json';

                $planes = [];
                if ($slotNum >= 0 && is_file($slotFile)) {
                    $rawSlot = @file_get_contents($slotFile);
                    $decodedSlot = is_string($rawSlot) ? json_decode($rawSlot, true) : [];
                    if (is_array($decodedSlot)) {
                        $planes = $decodedSlot;
                    }
                }

                return new JsonResponse([
                    'timestamp' => $ts,
                    'planes' => $planes,
                    'total' => count($indexData),
                ]);
            }

            return new JsonResponse(['timestamp' => null, 'planes' => [], 'total' => count($indexData)]);
        }

        return new JsonResponse([
            'timestamps' => array_map(static fn($item) => $item['ts'] ?? null, $indexData),
            'total' => count($indexData),
        ]);
    }

    #[Route('/api/ai-brief', name: 'api_ai_brief', methods: ['POST'])]
    public function aiBrief(Request $request): JsonResponse
    {
        $rawKey = $_ENV['GEMINI_API_KEY'] ?? $_SERVER['GEMINI_API_KEY'] ?? getenv('GEMINI_API_KEY') ?: '';
        $apiKey = trim((string)$rawKey, " \t\n\r\0\x0B\"'");

        if ($apiKey === '') {
            return new JsonResponse([
                'brief' => '⚠️ Липсва GEMINI_API_KEY в настройките на сървъра (.env или Render Environment).'
            ]);
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'Invalid payload'], 400);
        }

        $hex = strtoupper(trim((string)($payload['id'] ?? 'НЕИЗВЕСТЕН')));
        $hexLower = strtolower($hex);
        $callsign = strtoupper(trim((string)($payload['callsign'] ?? '')));
        $squawk = trim((string)($payload['squawk'] ?? '----'));
        $type = trim((string)($payload['type'] ?? 'Неизвестен тип'));
        $operator = trim((string)($payload['operator'] ?? 'Неизвестен оператор'));
        $altM = (int)($payload['altitude'] ?? 0);
        $speedKmh = (int)($payload['speed'] ?? 0);
        $trackDeg = (int)($payload['track'] ?? 0);
        $aziDeg = (int)($payload['bearing'] ?? 0);
        $distKm = round((float)($payload['distKm'] ?? 0), 1);
        $isMil = !empty($payload['isMilitary']);
        $route = trim((string)($payload['route'] ?? 'Няма данни'));
        $trailPts = is_array($payload['trail'] ?? null) ? array_slice($payload['trail'], -15) : [];

        $safeHex = preg_replace('/[^a-zA-Z0-9_-]/', '', $hexLower);
        $aiCacheFile = sys_get_temp_dir() . '/radar_ai_brief_' . $safeHex . '.txt';
        if ($safeHex !== '' && is_file($aiCacheFile) && $this->sub(time(), (int)@filemtime($aiCacheFile)) < 600) {
            $cachedBrief = trim((string)@file_get_contents($aiCacheFile));
            if ($cachedBrief !== '') {
                return new JsonResponse(['brief' => $cachedBrief, 'cached' => true]);
            }
        }

        $lastPt = !empty($trailPts) ? end($trailPts) : null;
        $planeLat = (float)($payload['lat'] ?? ($lastPt['lat'] ?? 43.3665));
        $planeLon = (float)($payload['lon'] ?? ($lastPt['lon'] ?? 24.6621));

        $osintQueries = [];
        if ($hex !== '' && !str_starts_with($hex, 'FR_')) {
            $osintQueries[] = [
                'name' => 'adsbdb_ac',
                'base' => 'adsbdb_ac',
                'url' => 'https://api.adsbdb.com/v0/aircraft/' . urlencode($hexLower),
            ];
            $osintQueries[] = [
                'name' => 'hexdb_ac',
                'base' => 'hexdb_ac',
                'url' => 'https://hexdb.io/api/v1/aircraft/' . urlencode($hexLower),
            ];
            $osintQueries[] = [
                'name' => 'live_telemetry',
                'base' => 'live_telemetry',
                'url' => 'https://api.adsb.lol/v2/hex/' . urlencode($hexLower),
            ];
        }
        if ($callsign !== '' && !str_starts_with($callsign, 'FR_')) {
            $cleanCs = trim((string)preg_replace('/\[.*?\]/', '', $callsign));
            if ($cleanCs !== '') {
                $osintQueries[] = [
                    'name' => 'adsbdb_cs',
                    'base' => 'adsbdb_cs',
                    'url' => 'https://api.adsbdb.com/v0/callsign/' . urlencode($cleanCs),
                ];
            }
        }
        $osintQueries[] = [
            'name' => 'meteo_terrain',
            'base' => 'meteo_terrain',
            'url' => sprintf(
                'https://api.open-meteo.com/v1/forecast?latitude=%.4f&longitude=%.4f&current=temperature_2m,wind_speed_10m,wind_direction_10m&hourly=wind_speed_850hPa,wind_direction_850hPa,wind_speed_300hPa,wind_direction_300hPa,temperature_300hPa&forecast_days=1',
                $planeLat,
                $planeLon
            ),
        ];

        $osintResponses = $this->curlFetchMany($osintQueries);

        $osintReg = 'Няма данни';
        $osintCountry = 'Няма данни';
        $osintFullType = $type;
        $osintRoute = $route;

        if (($osintResponses['adsbdb_ac']['code'] ?? 0) === 200) {
            $acObj = json_decode($osintResponses['adsbdb_ac']['body'], true)['response']['aircraft'] ?? null;
            if (is_array($acObj)) {
                $osintReg = (string)($acObj['registration'] ?? $osintReg);
                $osintCountry = (string)($acObj['registered_owner_country_name'] ?? $osintCountry);
                $osintFullType = trim(($acObj['manufacturer'] ?? '') . ' ' . ($acObj['type'] ?? $type));
                if (!empty($acObj['registered_owner'])) {
                    $operator = (string)$acObj['registered_owner'];
                }
            }
        }

        if (($osintResponses['hexdb_ac']['code'] ?? 0) === 200) {
            $hxObj = json_decode($osintResponses['hexdb_ac']['body'], true);
            if (is_array($hxObj)) {
                if ($osintReg === 'Няма данни' && !empty($hxObj['Registration'])) {
                    $osintReg = (string)$hxObj['Registration'];
                }
                if (($osintFullType === '' || $osintFullType === 'Неизвестен тип') && !empty($hxObj['Type'])) {
                    $osintFullType = trim(($hxObj['Manufacturer'] ?? '') . ' ' . $hxObj['Type']);
                }
                if (($operator === 'Неизвестен оператор' || $operator === 'Граждански полет') && !empty($hxObj['RegisteredOwners'])) {
                    $operator = (string)$hxObj['RegisteredOwners'];
                }
            }
        }

        if (($osintResponses['adsbdb_cs']['code'] ?? 0) === 200) {
            $frObj = json_decode($osintResponses['adsbdb_cs']['body'], true)['response']['flightroute'] ?? null;
            if (is_array($frObj)) {
                $orig = $frObj['origin']['municipality'] ?? ($frObj['origin']['name'] ?? '');
                $origIcao = $frObj['origin']['icao_code'] ?? '';
                $dest = $frObj['destination']['municipality'] ?? ($frObj['destination']['name'] ?? '');
                $destIcao = $frObj['destination']['icao_code'] ?? '';
                $airline = $frObj['airline']['name'] ?? '';
                $osintRoute = "{$orig} ({$origIcao}) -> {$dest} ({$destIcao})" . ($airline ? " | Авиокомпания: {$airline}" : '');
            }
        }

        $telemetryNote = 'Стандартно ADS-B излъчване';
        if (($osintResponses['live_telemetry']['code'] ?? 0) === 200) {
            $acLive = json_decode($osintResponses['live_telemetry']['body'], true)['ac'][0] ?? null;
            if (is_array($acLive)) {
                $tParts = [];
                if (isset($acLive['baro_rate'])) {
                    $vRateMps = round($this->mul((float)$acLive['baro_rate'], 0.00508), 1);
                    $vSign = $vRateMps > 0 ? '+' : '';
                    $tParts[] = "Верт. скорост: {$vSign}{$vRateMps} m/s";
                }
                if (isset($acLive['nav_altitude_mcp'])) {
                    $mcpMeters = (int)round($this->mul((float)$acLive['nav_altitude_mcp'], 0.3048));
                    $tParts[] = "Зададена височина в автопилота (MCP): {$mcpMeters} м";
                }
                if (isset($acLive['mach'])) {
                    $tParts[] = 'Бордови Mach: ' . round((float)$acLive['mach'], 2);
                }
                if (isset($acLive['rssi'])) {
                    $tParts[] = 'Ниво на сигнала (RSSI): ' . $acLive['rssi'] . ' dBFS';
                }
                if (isset($acLive['nic']) && (int)$acLive['nic'] < 5) {
                    $tParts[] = '⚠️ НИСКА GPS ТОЧНОСТ (NIC=' . $acLive['nic'] . ' - възможни РЕБ/GPS смущения!)';
                }
                if (!empty($acLive['r']) && $osintReg === 'Няма данни') {
                    $osintReg = (string)$acLive['r'];
                }
                if ($tParts !== []) {
                    $telemetryNote = implode(' | ', $tParts);
                }
            }
        }

        $terrainElevationM = 180;
        $aglMeters = (int)max(0, $this->sub($altM, $terrainElevationM));
        $windInfo = 'Няма данни';

        if (($osintResponses['meteo_terrain']['code'] ?? 0) === 200) {
            $meteo = json_decode($osintResponses['meteo_terrain']['body'], true);
            if (is_array($meteo)) {
                $terrainElevationM = (int)round((float)($meteo['elevation'] ?? 180));
                $aglMeters = (int)max(0, $this->sub($altM, $terrainElevationM));

                $hourIdx = (int)gmdate('G');
                if ($altM > 5500) {
                    $wSpd = (float)($meteo['hourly']['wind_speed_300hPa'][$hourIdx] ?? 0);
                    $wDir = (float)($meteo['hourly']['wind_direction_300hPa'][$hourIdx] ?? 0);
                } elseif ($altM > 1000) {
                    $wSpd = (float)($meteo['hourly']['wind_speed_850hPa'][$hourIdx] ?? 0);
                    $wDir = (float)($meteo['hourly']['wind_direction_850hPa'][$hourIdx] ?? 0);
                } else {
                    $wSpd = (float)($meteo['current']['wind_speed_10m'] ?? 0);
                    $wDir = (float)($meteo['current']['wind_direction_10m'] ?? 0);
                }

                $angleDiffRad = deg2rad($this->sub($wDir, $trackDeg));
                $headwindKmh = (int)round($this->mul($wSpd, cos($angleDiffRad)));
                $tasKmh = max(0, $speedKmh + $headwindKmh);
                $soundSpdKmh = $altM > 8000 ? 1065 : ($altM > 4000 ? 1140 : 1210);
                $estMach = round($tasKmh / $soundSpdKmh, 2);

                $windType = $headwindKmh >= 0 ? "насрещен {$headwindKmh} км/ч" : 'попътен ' . abs($headwindKmh) . ' км/ч';
                $windInfo = "Вятър на височината: " . round($wSpd) . " км/ч от " . round($wDir) . "° ({$windType}) | Истинска въздушна скорост (TAS): ~{$tasKmh} км/ч (Mach {$estMach})";
            }
        }

        $radarHorizonKm = (int)round($this->mul(4.12, sqrt(250) + sqrt(max(10, $altM))));
        $horizonStatus = $distKm <= $radarHorizonKm
            ? "В ПРЯКА РАДИОВИДИМОСТ (Радиохоризонт за тази височина: {$radarHorizonKm} км)"
            : "На ръба/отвъд стандартния радиохоризонт ({$radarHorizonKm} км) - приема се чрез рефракция/височинен коридор";

        $distDolnaKm = round(6371.0 * acos(min(1.0, max(-1.0,
                sin(deg2rad($planeLat)) * sin(deg2rad(43.451)) +
                cos(deg2rad($planeLat)) * cos(deg2rad(43.451)) * cos(deg2rad($planeLon - 24.503))
            ))), 1);

        $upperType = strtoupper(str_replace(['-', ' '], '', $osintFullType . ' ' . $type));
        $isDolnaTrainer = ($distDolnaKm <= 55.0) && (
                $isMil ||
                str_starts_with($hexLower, '45f4') ||
                str_contains($upperType, 'PC9') ||
                str_contains($upperType, 'L39') ||
                str_contains($upperType, 'PILATUS')
            );

        $checkOrbit = $isMil || $isDolnaTrainer;
        $maneuverProfile = $checkOrbit
            ? 'Прав курс (Стабилен)'
            : 'Граждански транзитен полет (проверката за пилотажни кръгове е изключена)';

        if ($checkOrbit && count($trailPts) >= 4) {
            $totalTurnDeg = 0.0;
            $prevBearing = null;
            for ($i = 1, $n = count($trailPts); $i < $n; $i++) {
                $prevIdx = (int)$this->sub($i, 1);
                $lat1 = (float)($trailPts[$prevIdx]['lat'] ?? 0);
                $lon1 = (float)($trailPts[$prevIdx]['lon'] ?? 0);
                $lat2 = (float)($trailPts[$i]['lat'] ?? 0);
                $lon2 = (float)($trailPts[$i]['lon'] ?? 0);
                $dLon = deg2rad($this->sub($lon2, $lon1));
                $y = $this->mul(sin($dLon), cos(deg2rad($lat2)));
                $x = $this->sub(
                    $this->mul(cos(deg2rad($lat1)), sin(deg2rad($lat2))),
                    $this->mul($this->mul(sin(deg2rad($lat1)), cos(deg2rad($lat2))), cos($dLon))
                );
                $segBrg = fmod(rad2deg(atan2($y, $x)) + 360.0, 360.0);

                if ($prevBearing !== null) {
                    $diff = abs($this->sub($segBrg, $prevBearing));
                    if ($diff > 180.0) {
                        $diff = $this->sub(360.0, $diff);
                    }
                    // Игнорираме скокове "напред-назад" (>145° за 1 тик от смяна на източник)
                    if ($diff <= 145.0) {
                        $totalTurnDeg += $diff;
                    }
                }
                $prevBearing = $segBrg;
            }
            $roundedTurn = (int)round($totalTurnDeg);
            $zoneNote = $isDolnaTrainer ? " в зоната на Долна Митрополия ({$distDolnaKm} км от LBPL)" : "";
            if ($roundedTurn >= 135) {
                $maneuverProfile = "АКТИВНО МАНЕВРИРАНЕ / ПИЛОТАЖНИ КРЪГОВЕ{$zoneNote} (натрупан завой {$roundedTurn}°)";
            } elseif ($roundedTurn >= 45) {
                $maneuverProfile = "Маневра за смяна на курса / Заход{$zoneNote} ({$roundedTurn}° сумарен завой)";
            } else {
                $maneuverProfile = "Праволинеен курс{$zoneNote} (отклонение {$roundedTurn}°)";
            }
        }
        $squawkNote = 'Стандартен транспондерен код от РВД';
        if ($squawk === '7700') {
            $squawkNote = '🚨 АВАРИЯ НА БОРДА (EMERGENCY 7700)!';
        } elseif ($squawk === '7600') {
            $squawkNote = '📻 ПЪЛНА ЗАГУБА НА РАДИОВРЪЗКА (NORDO / LOST COMMS 7600)!';
        } elseif ($squawk === '7500') {
            $squawkNote = '🚨 НЕЗАКОННА НАМЕСА / ОТВЛИЧАНЕ (HIJACK 7500)!';
        } elseif ($squawk === '7777') {
            $squawkNote = '⚔️ ВОЕНЕН ПРЕХВАТ / БОЙНО ДЕЖУРСТВО НА НАТО (MILITARY INTERCEPT 7777)';
        } elseif ($squawk === '7000' || $squawk === '1200') {
            $squawkNote = 'Визуален полет (VFR) на малка височина без инструментален план';
        } elseif ($squawk === '0000' || $squawk === '----' || $squawk === '') {
            $squawkNote = 'Скрит / Неактивен Mode-S код (чисто MLAT засичане)';
        }

        $milStatusText = $isMil ? 'ВОЕНЕН / ДЪРЖАВЕН БОРД' : 'Граждански / Търговски';
        $csDisplay = $callsign !== '' ? $callsign : 'НЯМА ПОЗИВНА';

        $lat1R = deg2rad($planeLat);
        $lon1R = deg2rad($planeLon);
        $brgR = deg2rad($trackDeg);

        $compassDirs = ['Север (С)', 'Североизток (СИ)', 'Изток (И)', 'Югоизток (ЮИ)', 'Юг (Ю)', 'Югозапад (ЮЗ)', 'Запад (З)', 'Северозапад (СЗ)'];
        $compassDir = $compassDirs[(int)round(fmod($trackDeg, 360) / 45) % 8];

        $angDist = $this->mul(15, $speedKmh / 60) / 111.12;
        $lat2R = asin($this->mul(sin($lat1R), cos(deg2rad($angDist))) + $this->mul($this->mul(cos($lat1R), sin(deg2rad($angDist))), cos($brgR)));
        $lon2R = $lon1R + atan2(
                $this->mul($this->mul(sin($brgR), sin(deg2rad($angDist))), cos($lat1R)),
                $this->sub(cos(deg2rad($angDist)), $this->mul(sin($lat1R), sin($lat2R)))
            );
        $projLat = round(rad2deg($lat2R), 4);
        $projLon = round(rad2deg($lon2R), 4);
        $dist15MinKm = round($this->mul($speedKmh / 60, 15));

        $waypoints = [
            ['name' => 'Плевен / Долна Митрополия (LBPL)', 'lat' => 43.451, 'lon' => 24.503],
            ['name' => 'Горна Оряховица (LBGO)', 'lat' => 43.151, 'lon' => 25.713],
            ['name' => 'София (LBSF)', 'lat' => 42.695, 'lon' => 23.406],
            ['name' => 'Граф Игнатиево / Пловдив (LBPG)', 'lat' => 42.290, 'lon' => 24.714],
            ['name' => 'Безмер / Ямбол (LBIA)', 'lat' => 42.455, 'lon' => 26.352],
            ['name' => 'Варна (LBWN)', 'lat' => 43.232, 'lon' => 27.825],
            ['name' => 'Бургас (LBBG)', 'lat' => 42.570, 'lon' => 27.515],
            ['name' => 'Букурещ Отопени (LROP)', 'lat' => 44.571, 'lon' => 26.085],
            ['name' => 'Констанца / М. Когълничану (LRCK)', 'lat' => 44.362, 'lon' => 28.488],
            ['name' => 'Крайова (LRCV)', 'lat' => 44.318, 'lon' => 23.888],
            ['name' => 'Белград (LYBE)', 'lat' => 44.818, 'lon' => 20.309],
            ['name' => 'Истанбул (LTFM)', 'lat' => 41.275, 'lon' => 28.751],
        ];

        $headingTargets = [];
        foreach ($waypoints as $wp) {
            $dLon = deg2rad($this->sub($wp['lon'], $planeLon));
            $y = $this->mul(sin($dLon), cos(deg2rad($wp['lat'])));
            $x = $this->sub(
                $this->mul(cos($lat1R), sin(deg2rad($wp['lat']))),
                $this->mul($this->mul(sin($lat1R), cos(deg2rad($wp['lat']))), cos($dLon))
            );
            $wpBrg = fmod(rad2deg(atan2($y, $x)) + 360.0, 360.0);

            $diff = abs($this->sub($trackDeg, $wpBrg));
            if ($diff > 180.0) {
                $diff = $this->sub(360.0, $diff);
            }

            $cosAngle = $this->mul(sin($lat1R), sin(deg2rad($wp['lat']))) + $this->mul($this->mul(cos($lat1R), cos(deg2rad($wp['lat']))), cos($dLon));
            $wpDistKm = round($this->mul(6371.0, acos(min(1.0, max(-1.0, $cosAngle)))));

            if ($diff <= 22.0 && $wpDistKm >= 8 && $wpDistKm <= 450) {
                $etaMin = $speedKmh > 40 ? (int)round($this->mul($wpDistKm / $speedKmh, 60)) : 0;
                $headingTargets[] = "{$wp['name']} (на {$wpDistKm} км, след ~{$etaMin} мин)";
            }
        }

        $vectorSummary = !empty($headingTargets)
            ? 'Насочен по курс към: ' . implode(' / ', array_slice($headingTargets, 0, 2))
            : "Транзитен коридор на {$compassDir} (след 15 мин на {$dist15MinKm} км -> коорд. {$projLat}, {$projLon})";

        $promptLines = [
            "Ти си началник на разузнавателен център за ПВО и OSINT.",
            "Направи извънземно точен експертен анализ САМО на български език (БЕЗ английски думи и БЕЗ звездички за удебеляване):",
            "",
            "[1. ДОСИЕ ОТ РЕГИСТРИТЕ (ADSBdb + HexDB)]",
            "- Позивна: {$csDisplay} | ICAO HEX: {$hex} | Бордна регистрация: {$osintReg} ({$osintCountry})",
            "- Тип машина: {$osintFullType} | Оператор: {$operator} | Клас: {$milStatusText}",
            "- Официален маршрут: {$osintRoute}",
            "",
            "[2. КИНЕМАТИКА, РЕЛЕФ И МЕТЕО НА ЕШЕЛОНА (Open-Meteo + Airplanes.live)]",
            "- Изчислен вектор движение и накъде отива: {$vectorSummary}",
            "- Барометрична височина: {$altM} м | Надморска височина на терена отдолу: {$terrainElevationM} м -> РЕАЛНА ВИСОЧИНА НАД РЕЛЕФА (AGL): {$aglMeters} м",
            "- Пътна скорост (GS): {$speedKmh} км/ч, Курс: {$trackDeg}° ({$compassDir}) | {$windInfo}",
            "- Автопилот и бордова телеметрия: {$telemetryNote}",
            "- Геометрия на следата: {$maneuverProfile}",
            "- Радиолокационна видимост: {$horizonStatus}",
            "- Транспондер (Squawk): {$squawk} ({$squawkNote})",
            "",
            "Изведи анализа на български точно в тези 4 кратки и ударни точки:",
            "1. ИДЕНТИФИКАЦИЯ И МИСИЯ: (Точен борд {$osintReg}, машина, база/оператор и дали полетът \"{$csDisplay}\" е редовен по разписание, чартър, карго или специална/военна задача).",
            "2. НАКЪДЕ ОТИВА, АЕРОДИНАМИКА И АВТОПИЛОТ: (Кажи ясно откъде и за къде лети самолетът според маршрута \"{$osintRoute}\" и изчисления вектор \"{$vectorSummary}\", коментирай реалната височина над терена AGL {$aglMeters}м, истинската скорост/Mach спрямо вятъра и какво прави автопилотът/следата).",
            "3. РАДИОЛОКАЦИОНЕН И SQUAWK СТАТУС: (Оцени радиохоризонта, точността на GPS/NIC и кода {$squawk}).",
            "4. ОПЕРАТИВНА ОЦЕНКА НА ДЕЖУРНИЯ: (1 категорично заключение на български за характера на целта и очакваното ѝ движение)."
        ];
        $prompt = implode("\n", $promptLines);

        $models = [
            'gemini-2.5-flash',
            'gemini-2.5-flash-lite',
            'gemini-2.0-flash',
            'gemini-3.5-flash-lite',
            'gemini-3.0-flash',
            'gemini-3.5-flash',
        ];

        $modelsCacheFile = sys_get_temp_dir() . '/radar_gemini_models_cache.json';
        $extraModels = [];
        if (is_file($modelsCacheFile) && $this->sub(time(), (int)@filemtime($modelsCacheFile)) < 21600) {
            $cachedModels = json_decode((string)@file_get_contents($modelsCacheFile), true);
            if (is_array($cachedModels)) {
                $extraModels = $cachedModels;
            }
        } else {
            $listUrl = 'https://generativelanguage.googleapis.com/v1beta/models?key=' . urlencode($apiKey);
            $listRes = $this->curlFetch($listUrl);
            if ($listRes['code'] === 200 && $listRes['body'] !== '') {
                $listData = json_decode($listRes['body'], true);
                foreach (($listData['models'] ?? []) as $m) {
                    $mName = str_replace('models/', '', (string)($m['name'] ?? ''));
                    $methods = (array)($m['supportedGenerationMethods'] ?? []);
                    if (
                        $mName !== '' &&
                        str_contains($mName, 'gemini') &&
                        in_array('generateContent', $methods, true)
                    ) {
                        $extraModels[] = $mName;
                    }
                }
                if ($extraModels !== []) {
                    @file_put_contents($modelsCacheFile, json_encode($extraModels));
                }
            }
        }

        foreach ($extraModels as $em) {
            if (!in_array($em, $models, true)) {
                $models[] = $em;
            }
        }

        $needGoogleSearch = $isMil
            || $osintRoute === 'Няма данни'
            || stripos($osintRoute, 'не е публикуван') !== false
            || stripos($osintRoute, 'Военен') !== false
            || $osintFullType === 'Неизвестен тип';

        $searchModes = $needGoogleSearch ? [true, false] : [false];

        $lastCode = 0;
        $lastErrorDetail = '';

        foreach ($models as $model) {
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($apiKey);

            foreach ($searchModes as $useSearchTool) {
                $bodyPayload = [
                    'contents' => [
                        ['parts' => [['text' => $prompt]]]
                    ],
                    'generationConfig' => [
                        'temperature' => 0.2,
                        'maxOutputTokens' => 1024,
                        'thinkingConfig' => [
                            'thinkingBudget' => 0,
                        ],
                    ],
                ];

                if ($useSearchTool) {
                    $bodyPayload['tools'] = [
                        ['google_search' => new \stdClass()]
                    ];
                }

                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_TIMEOUT => 18,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_POSTFIELDS => json_encode($bodyPayload, JSON_UNESCAPED_UNICODE),
                ]);

                $body = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlErr = curl_error($ch);
                curl_close($ch);

                if ($code === 400 && isset($bodyPayload['generationConfig']['thinkingConfig'])) {
                    unset($bodyPayload['generationConfig']['thinkingConfig']);
                    $ch = curl_init($url);
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_POST => true,
                        CURLOPT_TIMEOUT => 18,
                        CURLOPT_CONNECTTIMEOUT => 5,
                        CURLOPT_SSL_VERIFYPEER => true,
                        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                        CURLOPT_POSTFIELDS => json_encode($bodyPayload, JSON_UNESCAPED_UNICODE),
                    ]);
                    $body = curl_exec($ch);
                    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $curlErr = curl_error($ch);
                    curl_close($ch);
                }

                $lastCode = $code;

                if ($code === 200 && is_string($body) && $body !== '') {
                    $decoded = json_decode($body, true);
                    $parts = $decoded['candidates'][0]['content']['parts'] ?? [];
                    $text = '';
                    foreach ($parts as $part) {
                        if (isset($part['text']) && empty($part['thought'])) {
                            $text .= $part['text'];
                        }
                    }
                    $cleanText = trim($text);
                    if ($cleanText !== '') {
                        if ($safeHex !== '') {
                            @file_put_contents($aiCacheFile, $cleanText);
                        }
                        return new JsonResponse(['brief' => $cleanText]);
                    }
                }

                if (is_string($body) && $body !== '') {
                    $errDecoded = json_decode($body, true);
                    if (!empty($errDecoded['error']['message'])) {
                        $lastErrorDetail = (string)$errDecoded['error']['message'];
                    }
                } elseif ($curlErr !== '') {
                    $lastErrorDetail = $curlErr;
                }

                if ($code === 404) {
                    break;
                }
            }

            if (str_contains(strtolower($lastErrorDetail), 'api_key_invalid')) {
                break;
            }
        }

        $fallbackBrief = "1. ИДЕНТИФИКАЦИЯ И МИСИЯ: Борд {$osintReg} ({$osintCountry}), машина {$osintFullType}, оператор: {$operator} ({$milStatusText}). Позивна: {$csDisplay}.\n"
            . "2. НАКЪДЕ ОТИВА, АЕРОДИНАМИКА И АВТОПИЛОТ: Маршрут: {$osintRoute}. {$vectorSummary}. Реална височина над релефа AGL: {$aglMeters} м (барометрична {$altM} м), пътна скорост {$speedKmh} км/ч, курс {$trackDeg}° ({$compassDir}). {$windInfo}. {$telemetryNote}.\n"
            . "3. РАДИОЛОКАЦИОНЕН И SQUAWK СТАТУС: Транспондер {$squawk} ({$squawkNote}). {$horizonStatus}. Следа: {$maneuverProfile}.\n"
            . "4. ОПЕРАТИВНА ОЦЕНКА НА ДЕЖУРНИЯ: [Локален OSINT резерв - AI лимитът е временно достигнат (HTTP {$lastCode})] Целта се следи в реално време по данни от сензорите.";

        return new JsonResponse(['brief' => $fallbackBrief]);
    }

    private function appendHistorySnapshot(string $cacheDir, int $timestamp, array $planes): void
    {
        $indexFile = $cacheDir . '/radar_history_index.json';
        $indexData = [];

        if (is_file($indexFile)) {
            $raw = @file_get_contents($indexFile);
            $decoded = is_string($raw) ? json_decode($raw, true) : [];
            if (is_array($decoded)) {
                $indexData = $decoded;
            }
        }

        $last = end($indexData);
        if (is_array($last) && isset($last['ts']) && $this->sub($timestamp, (int)$last['ts']) < 15) {
            return;
        }

        $nextSlot = is_array($last) && isset($last['slot'])
            ? (((int)$last['slot'] + 1) % self::MAX_HISTORY_FRAMES)
            : 0;

        $compactPlanes = [];
        foreach ($planes as $p) {
            $compactPlanes[] = [
                'id' => $p['id'] ?? '',
                'callsign' => $p['callsign'] ?? '',
                'lat' => round((float)($p['lat'] ?? 0), 4),
                'lon' => round((float)($p['lon'] ?? 0), 4),
                'track' => (int)round((float)($p['track'] ?? 0)),
                'altitude' => (int)($p['altitude'] ?? 0),
                'speed' => (int)($p['speed'] ?? 0),
                'squawk' => $p['squawk'] ?? '----',
                'type' => $p['type'] ?? '',
                'operator' => $p['operator'] ?? '',
                'isMilitary' => !empty($p['isMilitary']),
            ];
        }

        $slotFile = $cacheDir . '/radar_hist_slot_' . $nextSlot . '.json';
        $slotJson = json_encode($compactPlanes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if (!is_string($slotJson) || @file_put_contents($slotFile, $slotJson, LOCK_EX) === false) {
            return;
        }

        $indexData[] = [
            'ts' => $timestamp,
            'slot' => $nextSlot,
        ];

        if (count($indexData) > self::MAX_HISTORY_FRAMES) {
            $indexData = array_slice($indexData, -self::MAX_HISTORY_FRAMES);
        }

        $indexJson = json_encode($indexData, JSON_UNESCAPED_UNICODE);
        if (is_string($indexJson)) {
            @file_put_contents($indexFile, $indexJson, LOCK_EX);
        }
    }

    private function curlFetchMany(array $providers): array
    {
        if (!function_exists('curl_multi_init') || !function_exists('curl_init')) {
            $results = [];
            foreach ($providers as $provider) {
                $results[$provider['name']] = $this->providerIsCoolingDown($provider['base'] ?? $provider['name'])
                    ? ['code' => 0, 'body' => '', 'error' => 'Cooldown', 'time_ms' => 0]
                    : $this->curlFetch($provider['url'], false, $provider['headers'] ?? [], $provider['post_body'] ?? null, (int)($provider['timeout'] ?? 4));
            }
            return $results;
        }

        $multi = curl_multi_init();
        $handles = [];
        $results = [];

        foreach ($providers as $provider) {
            $name = $provider['name'];
            $base = $provider['base'] ?? $name;

            if ($this->providerIsCoolingDown($base)) {
                $results[$name] = ['code' => 0, 'body' => '', 'error' => 'Cooldown', 'time_ms' => 0];
                continue;
            }

            $defaultHeaders = [
                'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                'Accept: application/json',
            ];
            $customHeaders = !empty($provider['headers']) && is_array($provider['headers'])
                ? $provider['headers']
                : $defaultHeaders;

            $ch = curl_init($provider['url']);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
                CURLOPT_TIMEOUT        => (int)($provider['timeout'] ?? 4),
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_ENCODING       => '',
                CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
                CURLOPT_HTTPHEADER     => $customHeaders,
            ]);
            if (isset($provider['post_body'])) {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $provider['post_body']);
            }
            $handles[$name] = [
                'handle' => $ch,
                'start' => microtime(true),
            ];
            curl_multi_add_handle($multi, $ch);
        }

        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0 && $status === CURLM_OK) {
                $selected = curl_multi_select($multi, 0.5);
                if ($selected === -1) {
                    usleep(10000);
                }
            }
        } while ($running > 0 && $status === CURLM_OK);

        foreach ($handles as $name => $item) {
            $ch = $item['handle'];
            $body = curl_multi_getcontent($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);

            $results[$name] = [
                'code' => $code,
                'body' => is_string($body) ? $body : '',
                'error' => $error,
                'time_ms' => (int)round($this->mul($this->sub(microtime(true), $item['start']), 1000)),
            ];

            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }

        curl_multi_close($multi);
        return $results;
    }

    private function curlFetch(string $url, bool $isFr24 = false, array $customHeaders = [], ?string $postBody = null, int $timeout = 3): array
    {
        if (!function_exists('curl_init')) {
            return ['code' => 0, 'body' => '', 'error' => 'No cURL', 'time_ms' => 0];
        }

        $headers = $customHeaders !== [] ? $customHeaders : [
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            'Accept: application/json, text/javascript, */*; q=0.01',
        ];

        if ($isFr24) {
            $headers[] = 'Origin: https://www.flightradar24.com';
            $headers[] = 'Referer: https://www.flightradar24.com/';
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($postBody !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $postBody);
        }

        $start = microtime(true);
        $body = curl_exec($ch);
        $elapsed = (int)round($this->mul($this->sub(microtime(true), $start), 1000));
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        return [
            'code' => $code,
            'body' => is_string($body) ? $body : '',
            'error' => $error,
            'time_ms' => $elapsed,
        ];
    }

    private function buildFr24Url(float $lat, float $lon): string
    {
        $north = min(90.0, round($lat + 4.5, 2));
        $south = max(-90.0, round($this->sub($lat, 4.5), 2));
        $west  = max(-180.0, round($this->sub($lon, 6.5), 2));
        $east  = min(180.0, round($lon + 6.5, 2));

        return "https://data-cloud.flightradar24.com/zones/fcgi/feed.js?bounds={$north},{$south},{$west},{$east}&faa=1&satellite=1&mlat=1&flarm=1&adsb=1&gnd=1&air=1&vehicles=0&estimated=1&maxage=120&gliders=1&stats=0";
    }

    private function buildOpenSkyUrl(float $lat, float $lon, float $radiusNm): string
    {
        $latDelta = $radiusNm / 60.0;
        $cosLat = max(0.15, abs(cos(deg2rad($lat))));
        $lonDelta = min(180.0, $radiusNm / $this->mul(60.0, $cosLat));

        $lamin = max(-90.0, round($this->sub($lat, $latDelta), 2));
        $lamax = min(90.0, round($lat + $latDelta + 2.0, 2));
        $lomin = max(-180.0, round($this->sub($lon, $lonDelta), 2));
        $lomax = min(180.0, round($lon + 16.0, 2));

        return 'https://opensky-network.org/api/states/all?' . http_build_query([
                'lamin' => $lamin,
                'lomin' => $lomin,
                'lamax' => $lamax,
                'lomax' => $lomax,
            ]);
    }

    private function providerIsCoolingDown(string $provider): bool
    {
        $file = sys_get_temp_dir() . '/radar_provider_' . md5($provider) . '.cooldown';

        if (!is_file($file)) {
            return false;
        }

        $timestamp = (int)@file_get_contents($file);
        if ($timestamp <= 0 || $this->sub(time(), $timestamp) > self::PROVIDER_COOLDOWN) {
            @unlink($file);
            return false;
        }

        return true;
    }

    private function putProviderInCooldown(string $provider): void
    {
        $file = sys_get_temp_dir() . '/radar_provider_' . md5($provider) . '.cooldown';
        @file_put_contents($file, (string)time(), LOCK_EX);
    }

    private function parsePlaneFinderProtobuf(string $rawBody, array &$planesMap, float $centerLat, float $centerLon): int
    {
        $readVarint = static function (string $buf, int &$pos, int $max): int {
            $res = 0;
            $shift = 0;
            while ($pos < $max) {
                $b = ord($buf[$pos++]);
                $res |= ($b & 0x7F) << $shift;
                if (($b & 0x80) === 0) {
                    break;
                }
                $shift += 7;
                if ($shift > 63) {
                    break;
                }
            }
            return $res;
        };

        $zigzag = static fn(int $v): int => ($v >> 1) ^ -($v & 1);

        $pos = 0;
        $end = strlen($rawBody);
        $payload = null;

        while ($pos < $end) {
            $tag = $readVarint($rawBody, $pos, $end);
            $field = $tag >> 3;
            $wire = $tag & 0x07;

            if ($wire === 2) {
                $len = $readVarint($rawBody, $pos, $end);
                if ($pos + $len > $end) {
                    break;
                }
                if ($field === 2) {
                    $payload = substr($rawBody, $pos, $len);
                    break;
                }
                $pos += $len;
            } elseif ($wire === 0) {
                $readVarint($rawBody, $pos, $end);
            } elseif ($wire === 1) {
                $pos += 8;
            } elseif ($wire === 5) {
                $pos += 4;
            } else {
                break;
            }
        }

        if (!is_string($payload) || $payload === '') {
            return 0;
        }

        $strCols = [];
        $packedCols = [];
        $pIn = 0;
        $lenIn = strlen($payload);

        while ($pIn < $lenIn) {
            $tag = $readVarint($payload, $pIn, $lenIn);
            $field = $tag >> 3;
            $wire = $tag & 0x07;

            if ($wire === 2) {
                $len = $readVarint($payload, $pIn, $lenIn);
                if ($pIn + $len > $lenIn) {
                    break;
                }
                $sub = substr($payload, $pIn, $len);
                $pIn += $len;

                if ($field >= 1 && $field <= 5) {
                    $strCols[$field][] = trim($sub);
                } elseif (in_array($field, [10, 11, 12, 15, 16], true)) {
                    $vals = [];
                    $sPos = 0;
                    $sLen = strlen($sub);
                    while ($sPos < $sLen) {
                        $vals[] = $readVarint($sub, $sPos, $sLen);
                    }
                    $packedCols[$field] = $vals;
                }
            } elseif ($wire === 0) {
                $readVarint($payload, $pIn, $lenIn);
            } elseif ($wire === 1) {
                $pIn += 8;
            } elseif ($wire === 5) {
                $pIn += 4;
            } else {
                break;
            }
        }

        $hexList = $strCols[1] ?? [];
        $count = count($hexList);
        if ($count === 0) {
            return 0;
        }

        $col10 = $packedCols[10] ?? [];
        $col11 = $packedCols[11] ?? [];
        $col12 = $packedCols[12] ?? [];
        $col15 = $packedCols[15] ?? [];
        $col16 = $packedCols[16] ?? [];

        $parsedCount = 0;

        for ($i = 0; $i < $count; $i++) {
            $hex = strtolower(trim((string)($hexList[$i] ?? '')));
            if ($hex === '' || strlen($hex) !== 6 || !ctype_xdigit($hex)) {
                continue;
            }

            if (!isset($col10[$i], $col11[$i])) {
                continue;
            }

            // Само чисто ZigZag декодиране (без brute-force на raw и без размяна на lat/lon)
            $lat = $zigzag((int)$col10[$i]) / 1000000.0;
            $lon = $zigzag((int)$col11[$i]) / 1000000.0;

            if (!is_finite($lat) || !is_finite($lon) || abs($lat) > 90.0 || abs($lon) > 180.0) {
                continue;
            }

            $lonDiff = $this->sub($lon, $centerLon);
            if (abs($this->sub($lat, $centerLat)) > 6.5 || $lonDiff < -7.5 || $lonDiff > 16.5) {
                continue;
            }

            $rawCallsign = trim((string)($strCols[2][$i] ?? ''));
            $reg = trim((string)($strCols[3][$i] ?? ''));
            $aircraftType = trim((string)($strCols[5][$i] ?? ''));

            // Височина: ZigZag в единици по 25 ft или директно във футове, с твърд таван 20 000 м
            $altRaw = $zigzag((int)($col12[$i] ?? 0));
            $altFeet = $altRaw > 0 ? ($altRaw <= 2000 ? $altRaw * 25.0 : (float)$altRaw) : 0.0;
            $altitudeMeters = max(0, (int)round($this->mul($altFeet, 0.3048)));
            if ($altitudeMeters > 20000) {
                continue;
            }

            $speedKnots = max(0.0, (float)($col15[$i] ?? 0));
            $speedKmh = (int)round($this->mul($speedKnots, 1.852));
            if ($speedKmh > 1400) {
                continue;
            }

            $trackRaw = (float)($col16[$i] ?? 0);
            $track = $trackRaw > 360.0 ? fmod($trackRaw / 10.0, 360.0) : fmod($trackRaw, 360.0);

            $isMil = $this->isKnownMilitary($hex, $rawCallsign, '----', $aircraftType, '', '', $reg);

            if (!$isMil && $altitudeMeters <= 0 && $speedKmh < 30) {
                continue;
            }

            $parsedCount++;

            $displayCallsign = $rawCallsign !== '' ? $rawCallsign : ($reg !== '' ? $reg : strtoupper($hex));
            if ($isMil && !str_contains($displayCallsign, '[ВОЕНЕН]')) {
                $displayCallsign .= ' [ВОЕНЕН]';
            }

            $existing = $planesMap[$hex] ?? null;
            if (is_array($existing)) {
                $existingIsModeS = str_contains((string)($existing['callsign'] ?? ''), '[MODE-S]');
                if (!$existingIsModeS && (($existing['speed'] ?? 0) > 0 || $speedKmh === 0)) {
                    if ($isMil && empty($existing['isMilitary'])) {
                        $existing['isMilitary'] = true;
                        if (!str_contains($existing['callsign'], '[ВОЕНЕН]')) {
                            $existing['callsign'] .= ' [ВОЕНЕН]';
                        }
                        $planesMap[$hex] = $existing;
                    }
                    continue;
                }
            }

            $planesMap[$hex] = [
                'id'         => $hex,
                'callsign'   => $displayCallsign,
                'lat'        => round($lat, 5),
                'lon'        => round($lon, 5),
                'track'      => $track,
                'altitude'   => $altitudeMeters,
                'speed'      => $speedKmh,
                'squawk'     => $existing['squawk'] ?? '----',
                'type'       => $aircraftType !== '' ? $aircraftType : ($existing['type'] ?? 'Няма данни'),
                'operator'   => $existing['operator'] ?? ($isMil ? 'Военновъздушни сили (ВВС)' : 'Граждански полет'),
                'age'        => 1.0,
                'isMilitary' => $isMil,
                '_rawLat'    => round($lat, 4),
                '_rawLon'    => round($lon, 4),
                '_source'    => 'planefinder',
            ];
        }

        return $parsedCount;
    }

    private function parseAdsbV2List(
        array  $aircraftList,
        array  &$planesMap,
        float  $centerLat,
        float  $centerLon,
        bool   $isMilitaryFeed,
        string $source
    ): void
    {
        foreach ($aircraftList as $ac) {
            if (!is_array($ac)) {
                continue;
            }

            $id = strtolower(trim((string)($ac['hex'] ?? $ac['icao24'] ?? '')));
            if ($id === '' || str_starts_with($id, '~')) {
                continue;
            }

            $rawCallsign = trim((string)($ac['flight'] ?? $ac['call'] ?? $ac['callsign'] ?? ''));
            $squawk = trim((string)($ac['squawk'] ?? '----'));
            $aircraftType = trim((string)($ac['t'] ?? $ac['type'] ?? ''));
            $desc = trim((string)($ac['desc'] ?? ''));
            $operator = trim((string)($ac['ownOp'] ?? $ac['op'] ?? $ac['operator'] ?? ''));
            $reg = trim((string)($ac['r'] ?? ''));

            $isStrictMilFeed = in_array(
                $source,
                ['cf-worker-mil', 'airplanes.live-mil', 'adsb.lol-mil', 'adsb.lol-ladd', 'adsb.fi-mil', 'intelsky-mil', 'flyitaly-mil', 'avioadsb-mil'],
                true
            );

            $dbFlags = (int)($ac['dbFlags'] ?? 0);
            $isMil = $isStrictMilFeed
                || (($dbFlags & 1) === 1)
                || (($dbFlags & 2) === 2)
                || $this->isKnownMilitary($id, $rawCallsign, $squawk, $aircraftType, $operator, $desc, $reg);

            $hasLiveLatLon = isset($ac['lat'], $ac['lon']) || isset($ac['latitude'], $ac['longitude']);

            $lat = $ac['lat'] ?? $ac['latitude'] ?? ($ac['lastPosition']['lat'] ?? null);
            $lon = $ac['lon'] ?? $ac['longitude'] ?? ($ac['lastPosition']['lon'] ?? null);

            if (!is_numeric($lat) || !is_numeric($lon)) {
                continue;
            }

            $lat = (float)$lat;
            $lon = (float)$lon;

            if ($hasLiveLatLon) {
                $seenPos = (float)($ac['seen_pos'] ?? ($ac['seen'] ?? 0.5));
            } else {
                $seenPos = (float)($ac['lastPosition']['seen_pos'] ?? 999.0);
            }

            $maxAllowedAge = $isMil ? 600.0 : self::MAX_POS_AGE_SEC;
            if ($seenPos > $maxAllowedAge) {
                continue;
            }

            $isModeSApproximate = !$hasLiveLatLon;

            $altBaro = $ac['alt_baro'] ?? null;
            $altGeom = $ac['alt_geom'] ?? $ac['alt'] ?? ($ac['lastPosition']['alt_baro'] ?? 0);
            $isOnGroundFlag = ($altBaro === 'ground' || !empty($ac['ground']));

            $numericAltFeet = is_numeric($altBaro) ? (float)$altBaro : (is_numeric($altGeom) ? (float)$altGeom : 0.0);
            $altitudeMeters = max(0, (int)round($this->mul($numericAltFeet, 0.3048)));

            $speedKnots = (float)($ac['gs'] ?? $ac['spd'] ?? $ac['tas'] ?? $ac['ias'] ?? 0);
            $speedKmh = (int)round($this->mul($speedKnots, 1.852));
            $track = (float)($ac['track'] ?? $ac['true_heading'] ?? $ac['mag_heading'] ?? $ac['calc_track'] ?? 0);

            if ($isModeSApproximate && $isMil && $speedKmh === 0 && $altitudeMeters > 2000) {
                $speedKmh = 650;
            }

            $projSec = min($seenPos, 15.0);
            if (!$isModeSApproximate && $projSec > 0.5 && $speedKmh > 40) {
                [$lat, $lon] = $this->projectPosition($lat, $lon, $track, $speedKmh, $projSec);
            }

            $lonDiff = $this->sub($lon, $centerLon);
            if (abs($this->sub($lat, $centerLat)) > 6.5 || $lonDiff < -7.5 || $lonDiff > 16.5) {
                continue;
            }

            if (!$isMil && ($isOnGroundFlag || $altitudeMeters <= 0) && $speedKmh < 30) {
                continue;
            }

            $existing = $planesMap[$id] ?? null;
            if (is_array($existing)) {
                if (!empty($existing['isMilitary'])) {
                    $isMil = true;
                }
                $existingIsModeS = str_contains((string)($existing['callsign'] ?? ''), '[MODE-S]');

                if ($isModeSApproximate && !$existingIsModeS) {
                    continue;
                }
                if ($isModeSApproximate === $existingIsModeS && ($existing['age'] ?? 999.0) <= $seenPos) {
                    continue;
                }
            }

            $isMlat = !empty($ac['mlat']) || (($ac['type'] ?? '') === 'mlat');

            $displayCallsign = $rawCallsign !== '' ? $rawCallsign : ($reg !== '' ? $reg : strtoupper($id));
            if ($isModeSApproximate && !str_contains($displayCallsign, 'MODE-S')) {
                $displayCallsign .= ' [MODE-S]';
            } elseif ($isMlat && !str_contains($displayCallsign, '[MLAT]')) {
                $displayCallsign .= ' [MLAT]';
            }
            if ($isMil && !str_contains($displayCallsign, '[ВОЕНЕН]')) {
                $displayCallsign .= ' [ВОЕНЕН]';
            }

            $roll = isset($ac['roll']) ? (float)$ac['roll'] : null;
            $mach = isset($ac['mach']) ? (float)$ac['mach'] : null;
            $baroRate = isset($ac['baro_rate']) ? (int)$ac['baro_rate'] : 0;
            $nic = isset($ac['nic']) ? (int)$ac['nic'] : 99;
            $nacP = isset($ac['nac_p']) ? (int)$ac['nac_p'] : 99;
            $sil = isset($ac['sil']) ? (int)$ac['sil'] : 99;

            $altMismatch = is_numeric($altBaro) && is_numeric($altGeom) && abs($this->sub((float)$altBaro, (float)$altGeom)) > 1000.0;
            $gpsJammed = ($nic >= 0 && $nic < 5) || ($nacP >= 0 && $nacP < 6) || ($sil >= 0 && $sil < 2) || $altMismatch;

            if ($gpsJammed && !str_contains($displayCallsign, '[РЕБ/GPS!]')) {
                $displayCallsign .= ' [РЕБ/GPS!]';
            }

            $planesMap[$id] = [
                'id' => $id,
                'callsign' => $displayCallsign,
                'lat' => round($lat, 5),
                'lon' => round($lon, 5),
                'track' => $track,
                'altitude' => $altitudeMeters,
                'speed' => $speedKmh,
                'squawk' => $squawk !== '' ? $squawk : ($existing['squawk'] ?? '----'),
                'type' => $desc !== '' ? $desc : ($aircraftType !== '' ? $aircraftType : ($existing['type'] ?? 'Няма данни')),
                'operator' => $operator !== '' ? $operator : ($existing['operator'] ?? ($isMil ? 'Военновъздушни сили (ВВС)' : 'Граждански полет')),
                'age' => round($seenPos, 1),
                'isMilitary' => $isMil,
                'roll' => $roll,
                'mach' => $mach,
                'baroRate' => $baroRate,
                'gpsJammed' => $gpsJammed,
                '_rawLat' => round((float)($ac['lat'] ?? $ac['latitude'] ?? ($ac['lastPosition']['lat'] ?? 0)), 4),
                '_rawLon' => round((float)($ac['lon'] ?? $ac['longitude'] ?? ($ac['lastPosition']['lon'] ?? 0)), 4),
                '_source' => $source,
            ];
        }
    }

    private function parseFr24Data(
        array $frData,
        array &$planesMap,
        float $centerLat,
        float $centerLon
    ): void
    {
        $now = time();

        foreach ($frData as $key => $val) {
            if (!is_array($val) || count($val) < 15) {
                continue;
            }

            $lat = $val[1] ?? null;
            $lon = $val[2] ?? null;
            if (!is_numeric($lat) || !is_numeric($lon)) {
                continue;
            }

            $lat = (float)$lat;
            $lon = (float)$lon;

            $lonDiff = $this->sub($lon, $centerLon);
            if (abs($this->sub($lat, $centerLat)) > 6.5 || $lonDiff < -7.5 || $lonDiff > 16.5) {
                continue;
            }

            $hex = strtolower(trim((string)($val[0] ?? '')));
            $id = $hex !== '' ? $hex : 'fr_' . strtolower(trim((string)$key));

            $track = (float)($val[3] ?? 0);
            $altFeet = (float)($val[4] ?? 0);
            $speedKnots = (float)($val[5] ?? 0);
            $squawk = trim((string)($val[6] ?? '----'));
            $aircraftType = trim((string)($val[8] ?? ''));
            $reg = trim((string)($val[9] ?? ''));
            $ts = (int)($val[10] ?? 0);
            $onGround = (int)($val[14] ?? 0);
            $rawCallsign = trim((string)($val[16] ?? $val[13] ?? ''));
            $operator = trim((string)($val[18] ?? ''));

            if ($aircraftType === 'GRND' || str_starts_with(strtoupper($rawCallsign), 'GND')) {
                continue;
            }

            $isMil = $this->isKnownMilitary($hex, $rawCallsign, $squawk, $aircraftType, $operator, '', $reg);

            $age = $ts > 0 ? max(0.0, $this->sub($now, $ts)) : 2.0;
            $maxAllowedAge = $isMil ? 180.0 : self::MAX_POS_AGE_SEC;
            if ($age > $maxAllowedAge) {
                continue;
            }

            $altitudeMeters = max(0, (int)round($this->mul($altFeet, 0.3048)));
            $speedKmh = (int)round($this->mul($speedKnots, 1.852));
            if ($age > 0.5 && $age <= 30.0 && $speedKmh > 40) {
                [$lat, $lon] = $this->projectPosition($lat, $lon, $track, $speedKmh, $age);
            }
            if (!$isMil && ($onGround === 1 || $altitudeMeters <= 0) && $speedKmh < 30) {
                continue;
            }

            $existing = $planesMap[$id] ?? null;
            if (is_array($existing)) {
                $existingIsModeS = str_contains((string)($existing['callsign'] ?? ''), '[MODE-S]');
                $frHasBetterPos = $existingIsModeS || (($existing['speed'] ?? 0) === 0 && $speedKmh > 0);

                if ($frHasBetterPos) {
                    $existing['lat'] = $lat;
                    $existing['lon'] = $lon;
                    $existing['track'] = $track;
                    $existing['speed'] = $speedKmh;
                    $existing['age'] = round($age, 1);
                    if ($altitudeMeters > 0) {
                        $existing['altitude'] = $altitudeMeters;
                    }
                    $cleanCs = trim(str_replace('[MODE-S]', '', (string)$existing['callsign']));
                    if ($rawCallsign !== '' && str_starts_with($cleanCs, strtoupper($id))) {
                        $cleanCs = $rawCallsign . (!empty($existing['isMilitary']) || $isMil ? ' [ВОЕНЕН]' : '');
                    }
                    $existing['callsign'] = trim((string)preg_replace('/\s+/', ' ', $cleanCs));
                }

                if ($isMil && empty($existing['isMilitary'])) {
                    $existing['isMilitary'] = true;
                    if (!str_contains($existing['callsign'], '[ВОЕНЕН]')) {
                        $existing['callsign'] .= ' [ВОЕНЕН]';
                    }
                    if ($existing['operator'] === 'Граждански полет') {
                        $existing['operator'] = 'Военновъздушни сили (ВВС)';
                    }
                }
                if (($existing['type'] === 'Няма данни' || $existing['type'] === '') && $aircraftType !== '') {
                    $existing['type'] = $aircraftType;
                }
                if (($existing['squawk'] === '----' || $existing['squawk'] === '') && $squawk !== '' && $squawk !== '0000') {
                    $existing['squawk'] = $squawk;
                }
                $planesMap[$id] = $existing;
                continue;
            }

            $displayCallsign = $rawCallsign !== '' ? $rawCallsign : ($reg !== '' ? $reg : ($aircraftType !== '' ? $aircraftType : strtoupper($id)));
            if ($isMil && !str_contains($displayCallsign, '[ВОЕНЕН]')) {
                $displayCallsign .= ' [ВОЕНЕН]';
            }

            $planesMap[$id] = [
                'id' => $id,
                'callsign' => $displayCallsign,
                'lat' => $lat,
                'lon' => $lon,
                'track' => $track,
                'altitude' => $altitudeMeters,
                'speed' => $speedKmh,
                'squawk' => ($squawk !== '' && $squawk !== '0000') ? $squawk : '----',
                'type' => $aircraftType !== '' ? $aircraftType : 'Няма данни',
                'operator' => $operator !== '' ? $operator : ($isMil ? 'Военновъздушни сили (ВВС)' : 'Граждански полет'),
                'age' => round($age, 1),
                'isMilitary' => $isMil,
                '_source' => 'FR24',
            ];
        }
    }

    private function parseOpenSkyList(
        array $states,
        array &$planesMap,
        float $centerLat,
        float $centerLon
    ): void
    {
        $now = time();

        foreach ($states as $st) {
            if (!is_array($st)) {
                continue;
            }

            $id = strtolower(trim((string)($st[0] ?? '')));
            $rawCallsign = trim((string)($st[1] ?? ''));
            $originCountry = trim((string)($st[2] ?? 'Граждански полет'));
            $posTime = (int)($st[3] ?? $st[4] ?? 0);
            $lon = $st[5] ?? null;
            $lat = $st[6] ?? null;
            $altMeters = $st[7] ?? $st[13] ?? 0;
            $onGround = !empty($st[8]);
            $velocityMs = (float)($st[9] ?? 0);
            $track = (float)($st[10] ?? 0);
            $squawk = trim((string)($st[14] ?? '----'));

            if ($id === '' || !is_numeric($lat) || !is_numeric($lon)) {
                continue;
            }

            $lat = (float)$lat;
            $lon = (float)$lon;

            if (abs($this->sub($lat, $centerLat)) > 5.5 || abs($this->sub($lon, $centerLon)) > 7.5) {
                continue;
            }

            $isMil = $this->isKnownMilitary($id, $rawCallsign, $squawk, '', $originCountry);
            $maxAllowedAge = $isMil ? 180.0 : self::MAX_POS_AGE_SEC;

            if ($posTime > 0 && $this->sub($now, $posTime) > $maxAllowedAge) {
                continue;
            }

            $existing = $planesMap[$id] ?? null;
            if (is_array($existing)) {
                $existingIsModeS = str_contains((string)($existing['callsign'] ?? ''), '[MODE-S]');
                if (!$existingIsModeS) {
                    continue;
                }
                if (!empty($existing['isMilitary'])) {
                    $isMil = true;
                }
            }

            $speedKmh = (int)round($this->mul($velocityMs, 3.6));
            $altitudeMeters = is_numeric($altMeters) ? max(0, (int)round((float)$altMeters)) : 0;

            if (!$isMil && ($onGround || $altitudeMeters <= 0) && $speedKmh < 30) {
                continue;
            }

            $displayCallsign = $rawCallsign !== '' ? $rawCallsign : strtoupper($id);

            if ($isMil && !str_contains($displayCallsign, '[ВОЕНЕН]')) {
                $displayCallsign .= ' [ВОЕНЕН]';
            }

            $planesMap[$id] = [
                'id' => $id,
                'callsign' => $displayCallsign,
                'lat' => $lat,
                'lon' => $lon,
                'track' => $track,
                'altitude' => $altitudeMeters,
                'speed' => $speedKmh,
                'squawk' => $squawk !== '' ? $squawk : ($existing['squawk'] ?? '----'),
                'type' => $existing['type'] ?? ($isMil ? 'Военен борд' : 'Въздушна цел'),
                'operator' => $originCountry,
                'age' => $posTime > 0 ? round(max(0.0, $this->sub($now, $posTime)), 1) : 1.0,
                'isMilitary' => $isMil,
                '_source' => 'opensky',
            ];
        }
    }

    private function isKnownMilitary(
        string $hex,
        string $callsign,
        string $squawk,
        string $type,
        string $operator,
        string $description = '',
        string $reg = ''
    ): bool
    {
        $hex = strtolower(trim($hex));
        $cs = strtoupper(trim($callsign));
        $squawk = trim($squawk);
        $type = strtoupper(str_replace(['-', ' '], '', trim($type)));
        $op = strtoupper(trim($operator));
        $desc = strtoupper(trim($description));
        $regClean = strtoupper(trim($reg));

        $civilCallsigns = [
            'THY', 'WZZ', 'WMT', 'RYR', 'RYS', 'DLH', 'LZB', 'AUA', 'BAW',
            'AFR', 'KLM', 'SWR', 'EZY', 'EJU', 'TAR', 'ROT', 'ASL', 'AEE',
            'PGT', 'SXS', 'CAI', 'LOT', 'TVS', 'BTI', 'ELAL', 'ELY', 'QTR',
            'UAE', 'ETD', 'FDB', 'TUK', 'BGH', 'VBB', 'LAZ',
        ];
        foreach ($civilCallsigns as $civ) {
            if ($cs !== '' && str_starts_with($cs, $civ)) {
                return false;
            }
        }

        if ($hex !== '') {
            if (
                str_starts_with($hex, '45f4') ||
                str_starts_with($hex, 'ae') ||
                str_starts_with($hex, 'af') ||
                str_starts_with($hex, '43c') ||
                str_starts_with($hex, '4d03') ||
                preg_match('/^3f[4-9a-b]/', $hex)
            ) {
                return true;
            }
        }

        if ($squawk === '7777') {
            return true;
        }

        if ($regClean !== '' && preg_match('/^(66\d|07[123]|11\d|20\d)$/', $regClean)) {
            return true;
        }

        $milPrefixes = [
            'BAF', 'BULAF', 'BGF', 'NATO', 'FORTE', 'LAGR', 'NCHO',
            'JAKE', 'RCH', 'RRR', 'ASCOT', 'DUKE', 'VIPER', 'COBRA',
            'HAWK', 'GAF', 'FAF', 'TUAF', 'HAF', 'ROAF', 'PLF',
            'SAM', 'SPAR', 'IAM', 'CNV', 'MMF', 'IAF', 'USAF',
            'HOMER', 'OLIVE', 'SNTRY', 'MAGIC', 'HOBO', 'GOLD',
            'CLEAN', 'PACK', 'PYTHON', 'REDEYE', 'BRK', 'BART',
        ];

        foreach ($milPrefixes as $prefix) {
            if ($cs !== '' && str_starts_with($cs, $prefix)) {
                return true;
            }
        }

        $milTypes = [
            'F16', 'C27J', 'C130', 'C30J', 'PC9', 'PC7', 'L39', 'MIG29',
            'SU25', 'UH60', 'CH47', 'MI8', 'MI17', 'MI24', 'AS32', 'AS532',
            'KC135', 'K35R', 'E3TF', 'E3CF', 'E737', 'C17', 'A400',
            'P8', 'POSEIDON', 'RQ4', 'MQ9', 'B52', 'R135', 'RC135', 'EP3',
            'F15', 'F18', 'F35', 'TYPH', 'EUFI', 'RAFL',
            'TB2', 'ANKA', 'AKINCI', 'E6', 'U2', 'V22',
        ];
        foreach ($milTypes as $milType) {
            if (($type !== '' && str_contains($type, $milType)) ||
                ($desc !== '' && str_contains($desc, $milType))) {
                return true;
            }
        }

        $milKeywords = [
            'AIR FORCE', 'MILITARY', 'NAVY', 'ARMY', 'NATO',
            'DEFENCE', 'DEFENSE', 'LUFTWAFFE', 'GUARD', 'COAST GUARD',
            'ВОЕННОВЪЗДУШ', 'ВВС', 'BULGARIA - AIR FORCE', 'ROYAL AIR FORCE',
        ];

        foreach ($milKeywords as $keyword) {
            if (($op !== '' && str_contains($op, $keyword)) ||
                ($desc !== '' && str_contains($desc, $keyword))) {
                return true;
            }
        }

        return false;
    }

    #[Route('/api/ships', name: 'api_ships', methods: ['GET'])]
    public function ships(): JsonResponse
    {
        $file = $this->getParameter('kernel.project_dir') . '/var/ais_ships.json';
        $ships = [];

        if (is_file($file)) {
            $ships = json_decode((string)@file_get_contents($file), true) ?? [];
        }

        if (empty($ships) || !is_file($file) || (time() - (int)@filemtime($file)) > 20) {
            $ships = $this->fetchLiveBlackSeaShipsHttp($file, is_array($ships) ? $ships : []);
        }

        return new JsonResponse(array_values($ships));
    }

    private function fetchLiveBlackSeaShipsHttp(string $cacheFile, array $existingList = []): array
    {
        $now = time();
        $shipsMap = [];

        foreach ($existingList as $s) {
            if (!empty($s['mmsi']) && ($now - (int)($s['lastSeen'] ?? 0)) <= 2700) {
                $shipsMap[(string)$s['mmsi']] = $s;
            }
        }

        $httpAttemptFile = sys_get_temp_dir() . '/radar_ships_http_attempt.ts';
        if (is_file($httpAttemptFile) && ($now - (int)@filemtime($httpAttemptFile)) < 30) {
            return array_values($shipsMap);
        }
        @touch($httpAttemptFile);

        $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

        $providers = [];

        if (!$this->providerIsCoolingDown('mst_blacksea_west')) {
            $providers[] = [
                'name' => 'mst_blacksea_west',
                'base' => 'mst_blacksea_west',
                'url'  => 'https://www.myshiptracking.com/requests/vesselsonmaptemp.php?type=json&minlat=41.2&maxlat=46.6&minlon=27.3&maxlon=34.0&zoom=7&_=' . $now,
                'headers' => [
                    'User-Agent: ' . $ua,
                    'Accept: application/json, text/plain, */*',
                    'Referer: https://www.myshiptracking.com/',
                    'X-Requested-With: XMLHttpRequest',
                ],
            ];
        }

        if (!$this->providerIsCoolingDown('mst_blacksea_east')) {
            $providers[] = [
                'name' => 'mst_blacksea_east',
                'base' => 'mst_blacksea_east',
                'url'  => 'https://www.myshiptracking.com/requests/vesselsonmaptemp.php?type=json&minlat=41.2&maxlat=46.8&minlon=34.0&maxlon=41.9&zoom=7&_=' . $now,
                'headers' => [
                    'User-Agent: ' . $ua,
                    'Accept: application/json, text/plain, */*',
                    'Referer: https://www.myshiptracking.com/',
                    'X-Requested-With: XMLHttpRequest',
                ],
            ];
        }

        if (!$this->providerIsCoolingDown('vf_blacksea')) {
            $providers[] = [
                'name' => 'vf_blacksea',
                'base' => 'vf_blacksea',
                'url'  => 'https://www.vesselfinder.com/api/pub/mp2?bbox=27.35%2C41.22%2C41.95%2C46.80&zoom=7&mmsi=0&ref=1',
                'headers' => [
                    'User-Agent: ' . $ua,
                    'Accept: application/json, text/plain, */*',
                    'Referer: https://www.vesselfinder.com/',
                ],
            ];
        }

        if ($providers === []) {
            return array_values($shipsMap);
        }

        $responses = $this->curlFetchMany($providers);
        $loadedCount = 0;

        foreach ($providers as $prov) {
            $name = $prov['name'];
            $base = $prov['base'];
            $res  = $responses[$name] ?? ['code' => 0, 'body' => ''];
            $code = (int)($res['code'] ?? 0);
            $body = trim((string)($res['body'] ?? ''));

            if (in_array($code, [401, 403, 429], true)) {
                $this->putProviderInCooldown($base);
                error_log(sprintf('[SHIP PROVIDER] %s HTTP=%d COOLDOWN', $name, $code));
                continue;
            }

            if ($code !== 200 || $body === '') {
                error_log(sprintf('[SHIP PROVIDER] %s HTTP=%d EMPTY', $name, $code));
                continue;
            }

            if (str_starts_with($name, 'mst_') && $body[0] !== '{' && $body[0] !== '[') {
                $lines = preg_split('/\r\n|\r|\n/', $body);
                foreach ($lines as $line) {
                    $cols = explode("\t", trim($line));
                    if (count($cols) < 6) continue;

                    if (strlen(trim($cols[1] ?? '')) === 9 && is_numeric($cols[1])) {
                        $sType = (int)$cols[0];
                        $mmsi  = trim($cols[1]);
                        $lat   = (float)$cols[2];
                        $lon   = (float)$cols[3];
                        $sog   = (float)$cols[4];
                        $cog   = (float)$cols[5];
                        $sName = strtoupper(trim($cols[6] ?? '')) ?: "MMSI {$mmsi}";
                    } else {
                        $mmsi  = trim($cols[0]);
                        $lat   = (float)($cols[1] ?? 0);
                        $lon   = (float)($cols[2] ?? 0);
                        $cog   = (float)($cols[3] ?? 0);
                        $sog   = (float)($cols[4] ?? 0);
                        $sName = strtoupper(trim($cols[5] ?? '')) ?: "MMSI {$mmsi}";
                        $sType = (int)($cols[6] ?? 70);
                    }

                    if ($mmsi === '' || $lat < 41.22 || $lat > 47.0 || $lon < 27.35 || $lon > 41.95) {
                        continue;
                    }

                    $prev = $shipsMap[$mmsi] ?? null;
                    $maxSog = $prev ? (float)($prev['maxRecentSog'] ?? 0) : 0.0;
                    if ($sog > 4.5) {
                        $maxSog = max($maxSog, $sog);
                    }

                    $shipsMap[$mmsi] = [
                        'mmsi'         => $mmsi,
                        'name'         => $sName,
                        'lat'          => $lat,
                        'lon'          => $lon,
                        'sog'          => $sog,
                        'maxRecentSog' => $maxSog,
                        'cog'          => $cog,
                        'rot'          => 0.0,
                        'heading'      => (int)$cog,
                        'navStatus'    => $sog < 0.4 ? 1 : 0,
                        'shipType'     => $sType > 0 ? $sType : 70,
                        'callsign'     => $prev['callsign'] ?? '',
                        'imo'          => $prev['imo'] ?? 0,
                        'destination'  => $prev['destination'] ?? '',
                        'draught'      => $prev['draught'] ?? 0.0,
                        'length'       => $prev['length'] ?? 0,
                        'width'        => $prev['width'] ?? 0,
                        'safetyText'   => $prev['safetyText'] ?? '',
                        'lastSeen'     => $now,
                    ];
                    $loadedCount++;
                }
                continue;
            }

            $data = json_decode($body, true);
            if (!is_array($data)) continue;

            $reports = $data['reports'] ?? $data['vessels'] ?? $data['data'] ?? $data;
            if (!is_array($reports)) continue;

            foreach ($reports as $r) {
                if (!is_array($r)) continue;

                $lat = $r['point']['latitude'] ?? $r['lat'] ?? $r['LAT'] ?? $r['latitude'] ?? null;
                $lon = $r['point']['longitude'] ?? $r['lon'] ?? $r['LON'] ?? $r['longitude'] ?? null;
                if (!is_numeric($lat) || !is_numeric($lon)) continue;

                $lat = (float)$lat;
                $lon = (float)$lon;
                if ($lat < 41.22 || $lat > 47.0 || $lon < 27.35 || $lon > 41.95) continue;

                $mmsi = (string)($r['mmsi'] ?? $r['MMSI'] ?? $r['id'] ?? '');
                if ($mmsi === '') continue;

                $sName = strtoupper(trim((string)($r['boatName'] ?? $r['SHIPNAME'] ?? $r['name'] ?? ''))) ?: "MMSI {$mmsi}";
                $sog   = isset($r['speedKmh']) ? round(((float)$r['speedKmh']) / 1.852, 1) : (float)($r['SPEED'] ?? $r['sog'] ?? 0);
                $cog   = (float)($r['bearingDeg'] ?? $r['COURSE'] ?? $r['cog'] ?? 0);
                $vType = (int)($r['vesselType'] ?? $r['TYPE'] ?? $r['type'] ?? 70);

                $prev = $shipsMap[$mmsi] ?? null;
                $maxSog = $prev ? (float)($prev['maxRecentSog'] ?? 0) : 0.0;
                if ($sog > 4.5) {
                    $maxSog = max($maxSog, $sog);
                }

                $shipsMap[$mmsi] = [
                    'mmsi'         => $mmsi,
                    'name'         => $sName,
                    'lat'          => $lat,
                    'lon'          => $lon,
                    'sog'          => $sog,
                    'maxRecentSog' => $maxSog,
                    'cog'          => $cog,
                    'rot'          => 0.0,
                    'heading'      => (int)$cog,
                    'navStatus'    => (int)($r['navStatus'] ?? ($sog < 0.4 ? 1 : 0)),
                    'shipType'     => $vType,
                    'callsign'     => trim((string)($r['callSign'] ?? $prev['callsign'] ?? '')),
                    'imo'          => (int)($r['imo'] ?? $prev['imo'] ?? 0),
                    'destination'  => trim((string)($r['destination'] ?? $r['DESTINATION'] ?? $prev['destination'] ?? '')),
                    'draught'      => (float)($r['draughtMeters'] ?? $prev['draught'] ?? 0),
                    'length'       => (int)($r['lengthMeters'] ?? $prev['length'] ?? 0),
                    'width'        => (int)($r['widthMeters'] ?? $prev['width'] ?? 0),
                    'safetyText'   => '',
                    'lastSeen'     => $now,
                ];
                $loadedCount++;
            }
        }

        if ($loadedCount > 0) {
            error_log(sprintf('[SHIPS FINAL] LOADED=%d TOTAL_CACHED=%d', $loadedCount, count($shipsMap)));
        }

        if (!empty($shipsMap)) {
            $dir = dirname($cacheFile);
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            @file_put_contents($cacheFile, json_encode(array_values($shipsMap), JSON_UNESCAPED_UNICODE), LOCK_EX);
        }

        return array_values($shipsMap);
    }

    #[Route('/api/ships-push', name: 'api_ships_push', methods: ['POST'])]
    public function shipsPush(Request $request): JsonResponse
    {
        $incoming = json_decode($request->getContent(), true);
        if (!is_array($incoming) || count($incoming) === 0) {
            return new JsonResponse(['ok' => false], 400);
        }

        $file = $this->getParameter('kernel.project_dir') . '/var/ais_ships.json';
        $now = time();
        $shipsMap = [];

        if (is_file($file)) {
            $existing = json_decode((string)@file_get_contents($file), true);
            if (is_array($existing)) {
                foreach ($existing as $s) {
                    if (is_array($s) && !empty($s['mmsi']) && ($now - (int)($s['lastSeen'] ?? 0)) <= 2700) {
                        $shipsMap[(string)$s['mmsi']] = $s;
                    }
                }
            }
        }

        foreach ($incoming as $s) {
            if (!is_array($s) || empty($s['mmsi'])) {
                continue;
            }
            $mmsi = (string)$s['mmsi'];
            $inSeen = (int)($s['lastSeen'] ?? $now);

            if (($now - $inSeen) > 2700) {
                continue;
            }

            if (!isset($shipsMap[$mmsi]) || $inSeen >= (int)($shipsMap[$mmsi]['lastSeen'] ?? 0)) {
                $shipsMap[$mmsi] = $s;
            }
        }

        @file_put_contents($file, json_encode(array_values($shipsMap), JSON_UNESCAPED_UNICODE), LOCK_EX);

        return new JsonResponse(['ok' => true, 'count' => count($shipsMap)]);
    }

    #[Route('/api/osint-feed', name: 'api_osint_feed', methods: ['GET'])]
    public function osintFeed(Request $request): JsonResponse
    {
        $force = $request->query->getBoolean('force', false);
        $items = $this->getBlackSeaOsintAlerts($force);

        $response = new JsonResponse([
            'updated_at' => gmdate('H:i:s') . ' UTC',
            'count'      => count($items),
            'alerts'     => $items,
        ]);
        $response->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return $response;
    }

    private function getBlackSeaOsintAlerts(bool $force = false): array
    {
        $cacheFile = sys_get_temp_dir() . '/radar_osint_blacksea.json';
        $now = time();

        if (!$force && is_file($cacheFile) && $this->sub($now, (int) @filemtime($cacheFile)) < 120) {
            $cached = @file_get_contents($cacheFile);
            $decoded = is_string($cached) ? json_decode($cached, true) : null;
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $channels = [
            ['name' => 'kpszsu',             'label' => 'ВВС ПВО Мониторинг',      'url' => 'https://t.me/s/kpszsu'],
            ['name' => 'war_monitor',        'label' => 'War Monitor (Радар)',     'url' => 'https://t.me/s/war_monitor'],
            ['name' => 'vanek_nikolaev',     'label' => 'Южен Радар (Ваньок)',     'url' => 'https://t.me/s/vanek_nikolaev'],
            ['name' => 'strategicaviationt', 'label' => 'Стратегическа Авиация',   'url' => 'https://t.me/s/strategicaviationt'],
            ['name' => 'itamilradar',        'label' => 'ItaMilRadar (NATO ISR)',  'url' => 'https://t.me/s/itamilradar'],
            ['name' => 'oko_ua',             'label' => 'Радар Черно Море',        'url' => 'https://t.me/s/oko_ua'],
            ['name' => 'crimeanwind',        'label' => 'Кримски Вятър OSINT',     'url' => 'https://t.me/s/Crimeanwind'],
            ['name' => 'monitorwarr',        'label' => 'Стратегически Радар',     'url' => 'https://t.me/s/monitorwarr'],
            ['name' => 'milinfolive',        'label' => 'НАТО/Черно море OSINT',   'url' => 'https://t.me/s/milinfolive'],
            ['name' => 'dva_majors',         'label' => 'Два Майора (Руски OSINT)','url' => 'https://t.me/s/dva_majors'],
            ['name' => 'chp_sevastopol',     'label' => 'ЧП Севастопол (Крим)',    'url' => 'https://t.me/s/chp_sevastopol'],
        ];

        $responses = $this->curlFetchMany($channels);

        $blackSeaLocations = [
            'рені', 'рени', 'кілія', 'килия', 'бессараб', 'затока', 'аккерман',
            'білгород-дністровськ', 'белгород-днестровск', 'татарбунар', 'болград',
            'чорного моря', 'чорне море', 'черного моря', 'черном море', 'акватор',
            'болгар', 'българ', 'варн', 'бургас', 'шабл', 'емона', 'емине', 'калиакр', 'созопол',
            'румун', 'румын', 'констанц', 'когълничан', 'когалничан', 'тулча', 'сулин', 'мангалия', 'босфор',
            'крим', 'крым', 'севастопол', 'белбек', 'бельбек', 'саки', 'новофедорів', 'новофедоров',
            'євпатор', 'евпатор', 'тарханкут', 'джанкой', 'керч', 'феодос', 'гвардійськ', 'гвардейск',
            'кача', 'мис чауда', 'чауда', 'новоросійськ', 'новороссийск', 'ейськ', 'приморсько-ахтарськ',
            'зміїн', 'змиин', 'одес', 'ізмаїл', 'измаил', 'вилкове', 'чорноморськ', 'южне', 'коблеве',
            'миколаїв', 'николаев', 'очаків', 'очаков', 'кінбурн', 'кинбурн', 'херсон',
            'ту-95', 'ту-22', 'міг-31к', 'миг-31к', 'калібр', 'калибр', 'онікс', 'оникс', 'циркон',
            'black sea', 'crimea', 'constanta', 'romania', 'bulgaria', 'varna', 'burgas',
            'bosphorus', 'snake island', 'odesa', 'sevastopol', 'novorossiysk', 'sinop', 'kogalniceanu',
        ];

        $militaryTargetTerms = [
            'artemis', 'challenger', 'typhoon', 'eurofighter', 'f-16', 'kc-135', 'a330',
            'бэк', 'безэкипажн', 'морской дрон', 'всу', 'опасность', 'тревога', 'отражают',
            'бпла', 'шахед', 'shahed', 'геран', 'мопед', 'балалайк', 'орлан', 'zala', 'ланцет', 'суперкам', 'supercam', 'форпост',
            'су-24', 'су-25', 'су-27', 'су-30', 'су-34', 'су-35', 'су-57', 'міг-29', 'миг-29', 'міг-31', 'миг-31',
            'ту-22', 'ту-95', 'ту-160', 'а-50', 'ил-76', 'іл-76', 'ан-26', 'бе-12', 'ка-27', 'ка-29', 'ка-52',
            'ми-8', 'мі-8', 'ми-24', 'мі-24', 'ми-28', 'гелікоптер', 'вертоліт', 'вертолет', 'винищувач', 'истребител',
            'бомбардувальник', 'авіац', 'авиац', 'літак', 'самолет', 'ракет', 'калібр', 'калибр', 'онікс', 'оникс',
            'іскандер', 'искандер', 'х-22', 'х-31', 'х-35', 'х-59', 'х-69', 'х-101', 'кинжал', 'кинджал', 'циркон', 'баліст',
            'пуски', 'пуск', 'виліт', 'вылет', 'зліт', 'взлет', 'курс', 'напрямк', 'ппо', 'пво', 'вибух', 'взрыв',
            'аеродром', 'аэродром', 'радар', 'рлс', 'корабел', 'фрегат', 'катер',
            'mission', 'patrol', 'surveillance', 'reconnaissance', 'isr', 'operating',
            'airborne', 'tanker', 'refueling', 'fighter', 'drone', 'uav', 'global hawk',
            'rq-4', 'forte', 'rc-135', 'rivet joint', 'p-8', 'poseidon', 'e-3', 'awacs',
        ];

        $excludedRegions = [
            'харків', 'харьков', 'барвінкове', 'сумщин', 'суми', 'шостк', 'вороніж', 'чернігів',
            'полтав', 'запорізьк', 'запоріжжя', 'синельник', 'дніпропетров', 'донецьк', 'луганськ',
            'куп\'янськ', 'покровськ', 'краматорськ', 'слов\'янськ', 'житомир', 'рівне', 'волин',
            'принтер', 'бумага а4', 'гауляйтер', 'подписывайтесь', 'підписуйтесь', 'донат', 'збір',
            'продемонстр', 'военный осведомитель', 'учениях',
            'ionian', 'mediterranean', 'adriatic', 'tyrrhenian', 'sigonella', 'baltic', 'kaliningrad',
        ];

        $translations = [
            'Ту-95МС'                      => 'стратегически ракетоносец Ту-95МС',
            'Ту-22М3'                      => 'далечен бомбардировач Ту-22М3',
            'БЭК'                          => 'морски дрон камикадзе (БЕК)',
            'БЭКи'                         => 'морски дронове камикадзе (БЕК)',
            'безэкипажный катер'           => 'морски дрон (БЕК)',
            'ракетная опасность'           => 'РАКЕТНА ОПАСНОСТ',
            'работает ПВО'                 => 'активна работа на ПВО',
            'отражают атаку'               => 'отразяват атака',
            'со стороны моря'              => 'откъм акваторията на Черно море',
            'operating over the Black Sea' => 'изпълнява разузнавателна мисия над Черно море',
            'over the Black Sea'           => 'над акваторията на Черно море',
            'Black Sea'                    => 'Черно море',
            'mission'                      => 'мисия',
            'surveillance'                 => 'разузнаване',
            'Чорного моря'                 => 'Черно море',
            'Чорне море'                   => 'Черно море',
            'з акваторії'                  => 'от акваторията на',
            'акваторії'                    => 'акваторията на',
            'акваторія'                    => 'акваторията',
            'в напрямку'                   => 'в посока',
            'у напрямку'                   => 'в посока',
            'напрямок'                     => 'посока',
            'курсом на'                    => 'с курс към',
            'курс на'                      => 'курс към',
            'крилата ракета'               => 'крилата ракета',
            'крилаті ракети'               => 'крилати ракети',
            'ударних БпЛА'                 => 'ударни дронове (БПЛА)',
            'реактивний БпЛА'              => 'реактивен дрон (БПЛА)',
            'Реактивний БпЛА'              => 'Реактивен дрон (БПЛА)',
            'розвідувальний БпЛА'          => 'разузнавателен дрон',
            'мопедів'                      => 'ударни дронове (Шахед)',
            'мопеди'                       => 'ударни дронове (Шахед)',
            'мопед'                        => 'ударен дрон (Шахед)',
            'балалайка'                    => 'ударен дрон (Шахед)',
            'ворожий'                      => 'противников',
            'ворожа'                       => 'противникова',
            'ворожої'                      => 'противникова',
            'тактичної авіації'            => 'тактическа авиация',
            'тактичною авіацією'           => 'тактическа авиация',
            'винищувач'                    => 'изтребител',
            'бомбардувальник'              => 'бомбардировач',
            'гелікоптер'                   => 'вертолет',
            'вертоліт'                     => 'вертолет',
            'Зміїний'                      => 'о-в Змийски',
            'Зміїного'                     => 'о-в Змийски',
            'Одещина'                      => 'Одеска област',
            'Одещину'                      => 'Одеска област',
            'Одесу'                        => 'Одеса',
            'Миколаївщина'                 => 'Николаевска област',
            'Миколаївщину'                 => 'Николаевска област',
            'Херсонщина'                   => 'Херсонска област',
            'Крим'                         => 'Крим',
            'Криму'                        => 'Крим',
            'Зліт'                         => 'Излитане на',
            'Виліт'                        => 'Излитане на',
            'Пуски'                        => 'Пускове на',
            'КАБ'                          => 'Управляеми авиобомби (КАБ)',
            'МіГ-31К'                      => 'МиГ-31К (носител на Кинжал)',
        ];

        $geoZones = [
            'рені'        => ['lat' => 45.457, 'lon' => 28.289, 'zone' => 'Граничен сектор Рени / Дунав (Граница с Румъния)'],
            'рени'        => ['lat' => 45.457, 'lon' => 28.289, 'zone' => 'Граничен сектор Рени / Дунав (Граница с Румъния)'],
            'кілія'       => ['lat' => 45.440, 'lon' => 29.260, 'zone' => 'Килийско гърло на Дунав (Граница с НАТО)'],
            'килия'       => ['lat' => 45.440, 'lon' => 29.260, 'zone' => 'Килийско гърло на Дунав (Граница с НАТО)'],
            'затока'      => ['lat' => 46.065, 'lon' => 30.455, 'zone' => 'Крайбрежие Затока / Днестровски лиман'],
            'білгород'    => ['lat' => 46.195, 'lon' => 30.340, 'zone' => 'Днестровски лиман (Белгород-Днестровски)'],
            'аккерман'    => ['lat' => 46.195, 'lon' => 30.340, 'zone' => 'Днестровски лиман (Аккерман)'],
            'татарбунар'  => ['lat' => 45.840, 'lon' => 29.610, 'zone' => 'Южна Бесарабия (Татарбунари)'],
            'бессараб'    => ['lat' => 45.750, 'lon' => 29.300, 'zone' => 'Направление Южна Бесарабия / Делта на Дунав'],
            'шабл'        => ['lat' => 43.560, 'lon' => 28.850, 'zone' => 'Сектор Шабла / Калиакра (БГ ПВО Зона)'],
            'калиакр'     => ['lat' => 43.360, 'lon' => 28.650, 'zone' => 'Нос Калиакра (Северна БГ акватория)'],
            'варн'        => ['lat' => 43.200, 'lon' => 28.350, 'zone' => 'Акватория Варненски залив'],
            'varna'       => ['lat' => 43.200, 'lon' => 28.350, 'zone' => 'Акватория Варненски залив'],
            'емона'       => ['lat' => 42.700, 'lon' => 28.150, 'zone' => 'Траверс нос Емине / Емона (Централна БГ зона)'],
            'емине'       => ['lat' => 42.700, 'lon' => 28.150, 'zone' => 'Траверс нос Емине / Емона (Централна БГ зона)'],
            'бургас'      => ['lat' => 42.480, 'lon' => 28.050, 'zone' => 'Акватория Бургаски залив'],
            'burgas'      => ['lat' => 42.480, 'lon' => 28.050, 'zone' => 'Акватория Бургаски залив'],
            'болгар'      => ['lat' => 43.050, 'lon' => 29.100, 'zone' => 'Изключителна икономическа зона на България'],
            'bulgaria'    => ['lat' => 43.050, 'lon' => 29.100, 'zone' => 'Изключителна икономическа зона на България'],
            'констанц'    => ['lat' => 44.250, 'lon' => 29.150, 'zone' => 'Сектор Констанца / М. Когълничану (НАТО База)'],
            'constanta'   => ['lat' => 44.250, 'lon' => 29.150, 'zone' => 'Сектор Констанца / М. Когълничану (НАТО База)'],
            'румун'       => ['lat' => 44.400, 'lon' => 29.600, 'zone' => 'Румънска акватория (Западно Черно море)'],
            'romania'     => ['lat' => 44.400, 'lon' => 29.600, 'zone' => 'Румънска акватория (Западно Черно море)'],
            'босфор'      => ['lat' => 41.450, 'lon' => 29.350, 'zone' => 'Подходи към пролива Босфор'],
            'bosphorus'   => ['lat' => 41.450, 'lon' => 29.350, 'zone' => 'Подходи към пролива Босфор'],
            'forte'       => ['lat' => 43.400, 'lon' => 31.200, 'zone' => 'Патрулен маршрут RQ-4 Global Hawk (НАТО)'],
            'global hawk' => ['lat' => 43.400, 'lon' => 31.200, 'zone' => 'Патрулен маршрут RQ-4 Global Hawk (НАТО)'],
            'rc-135'      => ['lat' => 43.650, 'lon' => 30.400, 'zone' => 'Зона за РТР RC-135 Rivet Joint (НАТО)'],
            'rivet'       => ['lat' => 43.650, 'lon' => 30.400, 'zone' => 'Зона за РТР RC-135 Rivet Joint (НАТО)'],
            'awacs'       => ['lat' => 43.800, 'lon' => 29.200, 'zone' => 'Зона за ДРЛОиУ E-3 AWACS (Западно Черно море)'],
            'p-8'         => ['lat' => 43.300, 'lon' => 29.500, 'zone' => 'Противолодъчен патрул P-8A Poseidon (НАТО)'],
            'poseidon'    => ['lat' => 43.300, 'lon' => 29.500, 'zone' => 'Противолодъчен патрул P-8A Poseidon (НАТО)'],
            'artemis'     => ['lat' => 44.100, 'lon' => 29.400, 'zone' => 'Разузнавателен патрул Challenger 650 ARTEMIS'],
            'змийски'     => ['lat' => 45.255, 'lon' => 30.204, 'zone' => 'Район о-в Змийски (СЗ Черно море)'],
            'зміїн'       => ['lat' => 45.255, 'lon' => 30.204, 'zone' => 'Район о-в Змийски (СЗ Черно море)'],
            'snake island'=> ['lat' => 45.255, 'lon' => 30.204, 'zone' => 'Район о-в Змийски (СЗ Черно море)'],
            'ізмаїл'      => ['lat' => 45.350, 'lon' => 28.850, 'zone' => 'Делтата на Дунав / Измаил'],
            'вилкове'     => ['lat' => 45.400, 'lon' => 29.580, 'zone' => 'Устие на Дунав / Вилково'],
            'чорноморськ' => ['lat' => 46.300, 'lon' => 30.660, 'zone' => 'Подходи към Черноморск / Одеса'],
            'одес'        => ['lat' => 46.150, 'lon' => 30.850, 'zone' => 'Одески залив (СЗ Черно море)'],
            'odesa'       => ['lat' => 46.150, 'lon' => 30.850, 'zone' => 'Одески залив (СЗ Черно море)'],
            'коблеве'     => ['lat' => 46.620, 'lon' => 31.200, 'zone' => 'Крайбрежие Коблево / Южне'],
            'очаків'      => ['lat' => 46.610, 'lon' => 31.540, 'zone' => 'Днепровско-Бугски лиман (Очаков)'],
            'очаков'      => ['lat' => 46.610, 'lon' => 31.540, 'zone' => 'Днепровско-Бугски лиман (Очаков)'],
            'кінбурн'     => ['lat' => 46.520, 'lon' => 31.600, 'zone' => 'Кинбурнска коса (СЗ Черно море)'],
            'миколаїв'    => ['lat' => 46.750, 'lon' => 31.900, 'zone' => 'Северно Причерноморие (Николаев)'],
            'николаев'    => ['lat' => 46.750, 'lon' => 31.900, 'zone' => 'Северно Причерноморие (Николаев)'],
            'херсон'      => ['lat' => 46.500, 'lon' => 32.500, 'zone' => 'Херсонско направление'],
            'тарханкут'   => ['lat' => 45.350, 'lon' => 32.480, 'zone' => 'Нос Тарханкут (Западен Крим)'],
            'євпатор'     => ['lat' => 45.180, 'lon' => 33.350, 'zone' => 'Акватория Евпатория (Крим)'],
            'евпатор'     => ['lat' => 45.180, 'lon' => 33.350, 'zone' => 'Акватория Евпатория (Крим)'],
            'саки'        => ['lat' => 45.090, 'lon' => 33.590, 'zone' => 'Авиобаза Саки / Новофедоровка (Крим)'],
            'новофедорів' => ['lat' => 45.090, 'lon' => 33.590, 'zone' => 'Авиобаза Саки / Новофедоровка (Крим)'],
            'кача'        => ['lat' => 44.770, 'lon' => 33.570, 'zone' => 'Авиобаза Кача (Северен Севастопол)'],
            'белбек'      => ['lat' => 44.680, 'lon' => 33.570, 'zone' => 'Авиобаза Белбек (Севастопол)'],
            'бельбек'      => ['lat' => 44.680, 'lon' => 33.570, 'zone' => 'Авиобаза Белбек (Севастопол)'],
            'севастопол'  => ['lat' => 44.550, 'lon' => 33.350, 'zone' => 'Акватория Севастопол'],
            'sevastopol'  => ['lat' => 44.550, 'lon' => 33.350, 'zone' => 'Акватория Севастопол'],
            'джанкой'     => ['lat' => 45.700, 'lon' => 34.410, 'zone' => 'Авиобаза Джанкой (Северен Крим)'],
            'гвардійськ'  => ['lat' => 45.110, 'lon' => 34.010, 'zone' => 'Авиобаза Гвардейское (Централен Крим)'],
            'чауда'       => ['lat' => 45.000, 'lon' => 35.830, 'zone' => 'Нос Чауда (Пусков полигон за БПЛА - Източен Крим)'],
            'феодос'      => ['lat' => 45.040, 'lon' => 35.380, 'zone' => 'Залив Феодосия (Източен Крим)'],
            'керч'        => ['lat' => 45.320, 'lon' => 36.470, 'zone' => 'Керченски проток'],
            'новоросій'   => ['lat' => 44.650, 'lon' => 37.750, 'zone' => 'ВМБ Новоросийск (Източно Черно море)'],
            'новороссий'  => ['lat' => 44.650, 'lon' => 37.750, 'zone' => 'ВМБ Новоросийск (Източно Черно море)'],
            'ту-22'       => ['lat' => 44.850, 'lon' => 34.800, 'zone' => 'Рубеж на Ту-22М3 над Черно море'],
            'су-30'       => ['lat' => 44.950, 'lon' => 31.850, 'zone' => 'Морска авиация Су-30СМ (Западно Черно море)'],
            'миг-31'      => ['lat' => 45.600, 'lon' => 37.500, 'zone' => 'Височинен рубеж МиГ-31К (Азовско/Черно море)'],
            'крим'        => ['lat' => 44.750, 'lon' => 33.850, 'zone' => 'Въздушно пространство на п-в Крим'],
            'crimea'      => ['lat' => 44.750, 'lon' => 33.850, 'zone' => 'Въздушно пространство на п-в Крим'],
        ];

        $alerts = [];
        $seenHashes = [];

        foreach ($channels as $ch) {
            $name = $ch['name'];
            $html = (string) ($responses[$name]['body'] ?? '');
            if ($html === '') {
                continue;
            }

            $blocks = explode('tgme_widget_message_wrap', $html);
            $recentBlocks = array_slice($blocks, -15);

            foreach ($recentBlocks as $block) {
                if (!preg_match('/<div class="tgme_widget_message_text[^"]*"[^>]*>(.*?)<\/div>/s', $block, $textMatch)) {
                    continue;
                }

                $rawText = strip_tags(str_replace(['<br/>', '<br>', '</p>'], "\n", $textMatch[1]));
                $cleanText = html_entity_decode(trim($rawText), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $cleanText = preg_replace('~https?://\S+~u', '', $cleanText);
                $cleanText = preg_replace('/\s+/', ' ', $cleanText);

                if (mb_strlen($cleanText) < 12 || mb_strlen($cleanText) > 420) {
                    continue;
                }

                $lower = mb_strtolower($cleanText, 'UTF-8');

                $isExcluded = false;
                foreach ($excludedRegions as $badWord) {
                    if (str_contains($lower, $badWord)) {
                        $isExcluded = true;
                        break;
                    }
                }
                if ($isExcluded) {
                    continue;
                }

                $hasLocation = false;
                foreach ($blackSeaLocations as $locKw) {
                    if (str_contains($lower, $locKw)) {
                        $hasLocation = true;
                        break;
                    }
                }
                if (!$hasLocation) {
                    continue;
                }

                $hasMilTarget = false;
                foreach ($militaryTargetTerms as $milKw) {
                    if (str_contains($lower, $milKw)) {
                        $hasMilTarget = true;
                        break;
                    }
                }
                if (!$hasMilTarget) {
                    continue;
                }

                $timestamp = $now;
                if (preg_match('/datetime="([^"]+)"/', $block, $timeMatch)) {
                    $parsedTs = strtotime($timeMatch[1]);
                    if ($parsedTs !== false) {
                        $timestamp = $parsedTs;
                    }
                }

                if ($this->sub($now, $timestamp) > 5400) {
                    continue;
                }

                $translatedText = strtr($cleanText, $translations);
                $dedupKey = md5(mb_substr($translatedText, 0, 50, 'UTF-8'));
                if (isset($seenHashes[$dedupKey])) {
                    continue;
                }
                $seenHashes[$dedupKey] = true;

                $lowerTranslated = mb_strtolower($translatedText, 'UTF-8');
                $coords = ['lat' => 44.35, 'lon' => 31.80, 'zone' => 'Централна акватория на Черно море'];
                foreach ($geoZones as $geoKey => $geoVal) {
                    if (str_contains($lowerTranslated, $geoKey) || str_contains($lower, $geoKey)) {
                        $coords = $geoVal;
                        break;
                    }
                }

                $jitterLat = $this->mul(((crc32($dedupKey) % 100) - 50), 0.0045);
                $jitterLon = $this->mul((((crc32($dedupKey . 'x') % 100) - 50)), 0.0065);

                $ageMin = max(1, (int) round($this->sub($now, $timestamp) / 60));

                $heading = null;
                $headingMap = [
                    'північно-західн'  => 315, 'северо-запад' => 315, 'северозапад' => 315,
                    'південно-західн'  => 225, 'юго-запад'    => 225, 'югозапад'    => 225,
                    'північно-східн'   => 45,  'северо-восток'=> 45,  'североизток' => 45,
                    'південно-східн'   => 135, 'юго-восток'   => 135, 'югоизток'    => 135,
                    'західн'           => 270, 'запад'        => 270, 'west'        => 270,
                    'північн'          => 0,   'север'        => 0,   'north'       => 0,
                    'південн'          => 180, 'юг'           => 180, 'south'       => 180,
                    'східн'            => 90,  'восток'       => 90,  'изток'       => 90,
                    'курс към одес'    => 310, 'посока одес'  => 310, 'на одес'     => 310,
                    'курс към николаев'=> 340, 'на миколаїв'  => 340, 'ольшанськ'   => 335,
                    'баштанк'          => 350, 'вознесенськ'  => 330, 'коблеве'     => 320,
                    'курс към очак'    => 330, 'на очаків'    => 330, 'чорноморськ' => 305,
                    'змийски'          => 260, 'ізмаїл'       => 265, 'вилкове'     => 265,
                    'рені'             => 265, 'кілія'        => 265, 'затока'      => 295,
                    'констанц'         => 245, 'варн'         => 235, 'бургас'      => 230,
                ];
                foreach ($headingMap as $dirKw => $deg) {
                    if (str_contains($lowerTranslated, $dirKw) || str_contains($lower, $dirKw)) {
                        $heading = $deg;
                        break;
                    }
                }

                $alerts[] = [
                    'source'   => $ch['label'],
                    'time_ago' => $ageMin < 60 ? "преди {$ageMin} мин" : 'преди ' . round($ageMin / 60, 1) . ' ч',
                    'ts'       => $timestamp,
                    'zone'     => $coords['zone'],
                    'lat'      => round($coords['lat'] + $jitterLat, 4),
                    'lon'      => round($coords['lon'] + $jitterLon, 4),
                    'heading'  => $heading,
                    'text'     => $translatedText,
                ];
            }
        }

        usort($alerts, static fn(array $a, array $b): int => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));
        $alerts = array_slice($alerts, 0, 12);

        @file_put_contents($cacheFile, json_encode($alerts, JSON_UNESCAPED_UNICODE), LOCK_EX);

        return $alerts;
    }

    private function buildAirNavRequest(float $north, float $south, float $west, float $east): string
    {
        $varint = static function (int $v): string {
            $out = '';
            while ($v >= 0x80) {
                $out .= chr(($v & 0x7F) | 0x80);
                $v >>= 7;
            }
            return $out . chr($v);
        };

        $pbStr = static fn(int $field, string $val): string =>
            $varint(($field << 3) | 2) . $varint(strlen($val)) . $val;

        $pbKv = static fn(string $k, string $v): string =>
        $pbStr(2, $pbStr(1, $k) . $pbStr(2, $v));

        $proto = '';
        foreach (['adsb', 'adsbsat', 'asdi', 'ocea', 'mlat', 'sate', 'uat', 'hfdl', 'esti', 'asdex', 'flarm', 'aust'] as $src) {
            $proto .= $pbStr(1, $src);
        }

        $bounds = sprintf('%.3f,%.3f,%.3f,%.3f', $north, $east, $south, $west);
        $params = [
            'zoom'         => '7',
            'bounds'       => $bounds,
            'designator'   => 'iata',
            'tz'           => 'local',
            'os'           => 'web',
            'class'        => '?,A,B,C,G,H,M',
            'durationFrom' => '0',
            'durationTo'   => '14',
            'distanceFrom' => '0',
            'distanceTo'   => '16000',
            'projType'     => 'globe',
        ];
        foreach ($params as $k => $v) {
            $proto .= $pbKv($k, $v);
        }

        foreach (['vehicles', 'ground', 'onair'] as $flag) {
            $proto .= $pbStr(3, $flag);
        }

        return pack('CN', 0, strlen($proto)) . $proto;
    }

    private function parseAirNavGrpcResponse(string $rawBody, array &$planesMap, float $centerLat, float $centerLon): int
    {
        $now = time();
        $totalLen = strlen($rawBody);
        $offset = 0;
        $rawCount = 0;

        $readVarint = static function (string $buf, int &$pos, int $max): int {
            $res = 0;
            $shift = 0;
            while ($pos < $max) {
                $b = ord($buf[$pos++]);
                $res |= ($b & 0x7F) << $shift;
                if (($b & 0x80) === 0) {
                    break;
                }
                $shift += 7;
                if ($shift > 63) {
                    break;
                }
            }
            return $res;
        };

        while ($offset + 5 <= $totalLen) {
            $frameType = ord($rawBody[$offset]);
            $frameLen = unpack('N', substr($rawBody, $offset + 1, 4))[1] ?? 0;
            $offset += 5;

            if ($frameLen <= 0 || $offset + $frameLen > $totalLen) {
                break;
            }

            if ($frameType === 0) {
                $pos = $offset;
                $end = $offset + $frameLen;

                while ($pos < $end) {
                    $tag = $readVarint($rawBody, $pos, $end);
                    $field = $tag >> 3;
                    $wire = $tag & 0x07;

                    if ($wire === 2) {
                        $len = $readVarint($rawBody, $pos, $end);
                        if ($pos + $len > $end) {
                            break;
                        }
                        if ($field === 1) {
                            $rawCount++;
                            $this->decodeAirNavFlight(
                                substr($rawBody, $pos, $len),
                                $planesMap,
                                $centerLat,
                                $centerLon,
                                $now,
                                $readVarint
                            );
                        }
                        $pos += $len;
                    } elseif ($wire === 0) {
                        $readVarint($rawBody, $pos, $end);
                    } elseif ($wire === 1) {
                        $pos += 8;
                    } elseif ($wire === 5) {
                        $pos += 4;
                    } else {
                        break;
                    }
                }
            }

            $offset += $frameLen;
        }

        return $rawCount;
    }

    private function decodeAirNavFlight(
        string   $msg,
        array    &$planesMap,
        float    $centerLat,
        float    $centerLon,
        int      $now,
        callable $readVarint
    ): void {
        $pos = 0;
        $end = strlen($msg);

        $rawCallsign = '';
        $lat = null;
        $lon = null;
        $ts = 0;
        $altFeet = 0;
        $aircraftType = '';
        $speedKnots = 0;
        $track = 0.0;
        $feedSource = '';
        $reg = '';
        $hex = '';
        $airline = '';

        while ($pos < $end) {
            $tag = $readVarint($msg, $pos, $end);
            $field = $tag >> 3;
            $wire = $tag & 0x07;

            if ($wire === 0) {
                $val = $readVarint($msg, $pos, $end);
                if ($field === 5) {
                    $ts = $val;
                } elseif ($field === 6) {
                    $altFeet = $val;
                } elseif ($field === 8) {
                    $speedKnots = $val;
                } elseif ($field === 9) {
                    $track = (float)$val;
                }
            } elseif ($wire === 5) {
                if ($pos + 4 > $end) {
                    break;
                }
                $fVal = unpack('g', substr($msg, $pos, 4))[1] ?? null;
                $pos += 4;
                if ($field === 3) {
                    $lat = (float)$fVal;
                } elseif ($field === 4) {
                    $lon = (float)$fVal;
                }
            } elseif ($wire === 2) {
                $len = $readVarint($msg, $pos, $end);
                if ($pos + $len > $end) {
                    break;
                }
                $str = substr($msg, $pos, $len);
                $pos += $len;
                match ($field) {
                    2  => $rawCallsign = trim($str),
                    7  => $aircraftType = trim($str),
                    11 => $feedSource = strtoupper(trim($str)),
                    12 => $reg = trim($str),
                    13 => $hex = strtolower(trim($str)),
                    16 => $airline = trim($str),
                    default => null,
                };
            } elseif ($wire === 1) {
                $pos += 8;
            } else {
                break;
            }
        }

        if ($hex === '' || $lat === null || $lon === null || !is_finite($lat) || !is_finite($lon)) {
            return;
        }

        $lonDiff = $this->sub($lon, $centerLon);
        if (abs($this->sub($lat, $centerLat)) > 6.5 || $lonDiff < -7.5 || $lonDiff > 16.5) {
            return;
        }

        $isMil = $this->isKnownMilitary($hex, $rawCallsign, '----', $aircraftType, $airline, '', $reg);
        $age = $ts > 0 ? max(0.0, $this->sub($now, $ts)) : 2.0;
        if ($age > ($isMil ? 180.0 : self::MAX_POS_AGE_SEC)) {
            return;
        }

        $altitudeMeters = max(0, (int)round($this->mul($altFeet, 0.3048)));
        $speedKmh = (int)round($this->mul($speedKnots, 1.852));

        if (!$isMil && $altitudeMeters <= 0 && $speedKmh < 30) {
            return;
        }

        $rawLat = round($lat, 4);
        $rawLon = round($lon, 4);

        if ($age > 0.5 && $age <= 20.0 && $speedKmh > 40) {
            [$lat, $lon] = $this->projectPosition($lat, $lon, $track, $speedKmh, $age);
        }

        $existing = $planesMap[$hex] ?? null;
        if (is_array($existing)) {
            $existingIsModeS = str_contains((string)($existing['callsign'] ?? ''), '[MODE-S]');
            if (!$existingIsModeS && ($existing['age'] ?? 999.0) <= $age) {
                if ($isMil && empty($existing['isMilitary'])) {
                    $existing['isMilitary'] = true;
                    if (!str_contains($existing['callsign'], '[ВОЕНЕН]')) {
                        $existing['callsign'] .= ' [ВОЕНЕН]';
                    }
                    $planesMap[$hex] = $existing;
                }
                return;
            }
        }

        $displayCallsign = $rawCallsign !== '' ? $rawCallsign : ($reg !== '' ? $reg : strtoupper($hex));
        if ($feedSource === 'MLAT' && !str_contains($displayCallsign, '[MLAT]')) {
            $displayCallsign .= ' [MLAT]';
        }
        if ($isMil && !str_contains($displayCallsign, '[ВОЕНЕН]')) {
            $displayCallsign .= ' [ВОЕНЕН]';
        }

        $planesMap[$hex] = [
            'id'         => $hex,
            'callsign'   => $displayCallsign,
            'lat'        => round($lat, 5),
            'lon'        => round($lon, 5),
            'track'      => $track,
            'altitude'   => $altitudeMeters,
            'speed'      => $speedKmh,
            'squawk'     => $existing['squawk'] ?? '----',
            'type'       => $aircraftType !== '' ? $aircraftType : ($existing['type'] ?? 'Няма данни'),
            'operator'   => $airline !== '' ? $airline : ($existing['operator'] ?? ($isMil ? 'Военновъздушни сили (ВВС)' : 'Граждански полет')),
            'age'        => round($age, 1),
            'isMilitary' => $isMil,
            '_rawLat'    => $rawLat,
            '_rawLon'    => $rawLon,
            '_source'    => 'airnav',
        ];
    }
}
