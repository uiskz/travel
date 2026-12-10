<?php
declare(strict_types=1);

namespace Uiskz\Travel\Logging;

use Psr\Log\LoggerInterface;

/**
 * Logs supplier exchanges ({@see Exchange}) to a PSR-3 logger, at debug level, with the
 * secrets masked.
 *
 * The application gives the logger in the provider config (`logger`) and decides where the
 * records go; a package needs nothing but psr/log. A provider names its secrets by
 * overriding {@see self::logSecrets()} (its passwords, tokens) and, when it uses field names
 * {@see Redactor::DEFAULT_FIELDS} does not know, {@see self::logRedactor()}.
 *
 * Logging never throws: a log must not cost a booking.
 *
 * @package Uiskz\Travel
 */
trait ExchangeLoggingTrait
{
    /** Where exchanges and other messages are logged; nothing is logged without it. */
    protected ?LoggerInterface $logger = null;

    /** Bytes kept of each logged request or response body; 0 keeps everything. */
    protected int $logBodyLimit = 2097152;

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    public function getLogger(): ?LoggerInterface
    {
        return $this->logger;
    }

    protected function logExchange(Exchange $exchange): void
    {
        if ($this->logger === null) {
            return;
        }

        try {
            $exchange = $exchange->redacted($this->logRedactor(), $this->logBodyLimit);
            $context = $this->exchangeLogContext();
            $context[Exchange::CONTEXT_KEY] = $exchange->toArray();
            $this->logger->debug($exchange->summary(), $context);
        } catch (\Throwable) {
            // Logging is best effort.
        }
    }

    /**
     * The secret values of this provider, masked wherever they appear in a logged exchange:
     * its passwords, keys and session tokens.
     *
     * @return array<string|int|null>
     */
    protected function logSecrets(): array
    {
        return [];
    }

    protected function logRedactor(): Redactor
    {
        return new Redactor($this->logSecrets());
    }

    /**
     * Context logged with every exchange besides the exchange itself. The application adds
     * the provider's identity too; this is what the package knows of it.
     *
     * @return array<string, mixed>
     */
    protected function exchangeLogContext(): array
    {
        return ['provider_class' => static::class];
    }
}
