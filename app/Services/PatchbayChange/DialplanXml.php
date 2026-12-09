<?php

namespace App\Services\PatchbayChange;

use DOMDocument;
use DOMElement;
use DOMXPath;

/** Reads routes out of a stored dialplan. */
final class DialplanXml
{
    /** Applications that set a call up and do not route it. */
    private const SETUP = ['set', 'export', 'unset', 'record_session', 'tone_detect', 'answer', 'sleep', 'log'];

    private DOMXPath $xpath;

    private function __construct(DOMDocument $document)
    {
        $this->xpath = new DOMXPath($document);
    }

    public static function parse(?string $xml): ?self
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = trim((string) $xml) !== '' && $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded ? new self($document) : null;
    }

    /**
     * Where an inbound number goes: the routing actions of its own condition. The conditions
     * before it (regex="all") are the per-caller exceptions.
     *
     * @return array{field: string, actions: array<int, array{0: string, 1: string}>}|null
     */
    public function inboundRoute(): ?array
    {
        $condition = $this->xpath->query('/extension/condition[not(@regex)][last()]')->item(0);

        return $condition instanceof DOMElement
            ? ['field' => $condition->getAttribute('field'), 'actions' => $this->routes($condition)]
            : null;
    }

    /** @return string[] one "wday|start|end|app|data" per weekly opening slot */
    public function weeklySlots(): array
    {
        $slots = [];
        foreach ($this->xpath->query('//condition[@wday and @time-of-day]') as $condition) {
            [$start, $end] = array_pad(explode('-', $condition->getAttribute('time-of-day'), 2), 2, '');
            foreach (explode(',', $condition->getAttribute('wday')) as $day) {
                foreach ($this->routes($condition) as [$app, $data]) {
                    $slots[] = implode('|', [trim($day), $start, $end, $app, $data]);
                }
            }
        }

        return $slots;
    }

    private function routes(DOMElement $condition): array
    {
        $routes = [];
        foreach ($this->xpath->query('action', $condition) as $action) {
            if (! in_array($action->getAttribute('application'), self::SETUP, true)) {
                $routes[] = [$action->getAttribute('application'), $action->getAttribute('data')];
            }
        }

        return $routes;
    }
}
