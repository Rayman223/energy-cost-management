<?php

declare(strict_types=1);

namespace App\Service;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Client ENTSO-E Transparency Platform — prix day-ahead (document A44).
 *
 * Effectue l'appel HTTP puis délègue le parsing à EntsoePriceParser (logique pure).
 * Doc : https://transparency.entsoe.eu/ (token gratuit sur inscription).
 */
final class EntsoePriceClient
{
    private const DOCUMENT_TYPE = 'A44';
    private const RETRY_DELAYS = [5, 15];

    /**
     * @param Closure(string, int): array<string, mixed> $get Requête HTTP et délai maximal.
     * @param Closure(int, int, int, int): void $waitBeforeRetry Numéro de la prochaine tentative,
     *        délai en secondes, statut HTTP et code cURL.
     */
    public function __construct(
        private readonly Closure $get,
        private readonly EntsoePriceParser $parser,
        private readonly string $apiUrl,
        private readonly string $securityToken,
        private readonly string $biddingZone,
        private readonly Closure $waitBeforeRetry,
        private readonly int $timeout = 30,
    ) {
    }

    /**
     * Récupère les prix day-ahead pour la fenêtre [$from, $to[.
     *
     * @return array<int, array{period_start: DateTimeImmutable, resolution_min: int, price_eur_kwh: float}>
     *
     * @throws RuntimeException En cas d'erreur HTTP, de token invalide ou de réponse illisible.
     */
    public function fetchDayAheadPrices(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $utc   = new DateTimeZone('UTC');
        $query = http_build_query([
            'securityToken'                 => $this->securityToken,
            'documentType'                  => self::DOCUMENT_TYPE,
            'contract_MarketAgreement.type' => 'A01',
            'in_Domain'                     => $this->biddingZone,
            'out_Domain'                    => $this->biddingZone,
            'periodStart'                   => $from->setTimezone($utc)->format('YmdHi'),
            'periodEnd'                     => $to->setTimezone($utc)->format('YmdHi'),
        ]);

        $url = $this->apiUrl . (str_contains($this->apiUrl, '?') ? '&' : '?') . $query;

        for ($attempt = 1; ; ++$attempt) {
            $result = ($this->get)($url, $this->timeout);
            $body = is_string($result['body'] ?? null) ? $result['body'] : '';

            if (($result['ok'] ?? false) === true) {
                return $this->parser->parse($body);
            }

            $status = (int) ($result['status'] ?? 0);
            $errno = (int) ($result['curl_errno'] ?? 0);
            $reason = $this->parser->errorReason($body);
            $delay = self::RETRY_DELAYS[$attempt - 1] ?? null;
            $retryable = self::isRetryable($status, $errno, $reason);

            if ($delay === null || !$retryable) {
                $error = is_string($result['error'] ?? null) ? $result['error'] : '';
                $detail = $reason ?? ($error !== '' ? $error : 'réponse non-2xx');
                $message = sprintf('Erreur API ENTSO-E (HTTP %d): %s', $status, $detail);
                throw $retryable ? new EntsoeTemporaryFailure($message) : new RuntimeException($message);
            }

            ($this->waitBeforeRetry)($attempt + 1, $delay, $status, $errno);
        }
    }

    private static function isRetryable(int $status, int $errno, ?string $reason): bool
    {
        return match (true) {
            in_array($status, [408, 500, 502, 503, 504, 599], true) => true,
            // ENTSO-E peut signaler le timeout de son serveur amont dans un acquittement HTTP 400.
            $status === 400 => $reason !== null && stripos($reason, 'connect timeout error occurred') !== false,
            $status === 0 || ($status >= 200 && $status < 300) => in_array($errno, [
                CURLE_COULDNT_RESOLVE_HOST,
                CURLE_COULDNT_CONNECT,
                CURLE_PARTIAL_FILE,
                CURLE_OPERATION_TIMEDOUT,
                CURLE_GOT_NOTHING,
                CURLE_SEND_ERROR,
                CURLE_RECV_ERROR,
            ], true),
            default => false,
        };
    }
}
