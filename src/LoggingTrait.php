<?php
declare(strict_types=1);

namespace Uiskz\Travel;


/**
 * Trait with helper functions to log request/response data.
 * @author Dmitriy Gritsenko <dg@uis.kz>
 * @package Uiskz\Travel
 * @version 1.0.0
 */
trait LoggingTrait
{
    /**
     * Directory to store all request/response logs. If empty, logs will not be saved.
     * @var string
     */
    protected string $logsPath = '';

    /**
     * Logs a call as two files under {@see self::$logsPath} and, when the class logs exchanges
     * ({@see \Uiskz\Travel\Logging\ExchangeLoggingTrait}), as an exchange too: a package that
     * logs this way is in the application log without changes. Bodies reach this method as
     * the caller has masked them; the exchange log masks them again.
     * New code logs with logExchange(), which also keeps the URL, the status and the duration.
     */
    public function logRequestResponse(string $tag, string $request, string $response): void
    {
        if (method_exists($this, 'logExchange')) {
            $this->logExchange(new \Uiskz\Travel\Logging\Exchange(
                operation: $tag,
                requestBody: $request,
                responseBody: $response,
            ));
        }

        if (empty($this->logsPath)) {
            return;
        }
        $targetDir = $this->getLogsPath();
        $now = new \DateTime();

        $baseFileName = $targetDir . '/' . $now->format('Hisv') . '_' . $tag;
        $this->logMessage($baseFileName . '_RQ.log', $request);
        $this->logMessage($baseFileName . '_RS.log', $response);
    }

    /**
     * Retrieves the full path to the logs directory for the current date.
     *
     * The path includes year-month and day subdirectories, ensuring logs are organized by date.
     *
     * @return string The full directory path (without a trailing slash) for storing logs, based on the current date
     * in the default timezone.
     */
    protected function getLogsPath(): string
    {
        $date = new \DateTime();
        return $this->logsPath . '/' . $date->format('Y-m') . '/' . $date->format('d');
    }

    /**
     * Logs a message to a specified file.
     *
     * @param string $fileName Full absolute file path. The name of the file where the message will be logged.
     * @param string $message The content of the message to be logged.
     *
     * @return void
     */
    protected function logMessage(string $fileName, string $message): void
    {
        if (empty($this->logsPath)) {
            return;
        }
        $parentDir = dirname($fileName);
        if (!file_exists($parentDir)) {
            mkdir($parentDir, 0777, true);
        }

        file_put_contents($fileName, $message);
    }
}