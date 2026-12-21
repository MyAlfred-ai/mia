<?php

declare(strict_types=1);

/**
 * Lectures Google Agenda par le serveur MCP officiel de Google
 * (`calendarmcp.googleapis.com`) : liste des agendas, recherche et lecture
 * d'évènements. La mise en forme rendue au modèle est celle de la voie API
 * (`UserCalendarService::eventRows` / `eventDetail`, partagées) : le serveur
 * rend le MÊME objet évènement que l'API Calendar v3 (start/end
 * `{date|dateTime, timeZone}`, attendees, organizer, recurrence,
 * recurringEventId, htmlLink) et les mêmes identifiants — vérifié sur des
 * réponses réelles le 2026-12-10 (l'`eid` du lien décode l'identifiant de
 * l'API). Seule différence lue : un invité facultatif s'y écrit
 * `optionalAttendee` (l'API : `optional`).
 *
 * Bornes de temps : le serveur attend une heure LOCALE sans décalage ni « Z »
 * (`2026-04-30T10:00:00`) et le fuseau IANA à part (`timeZone`) — fiche de
 * `list_events`. Les créneaux libres et les écritures restent sur l'API.
 */
final class CalendarMcp
{
    public const TOOL_CALENDARS = 'list_calendars';
    public const TOOL_EVENTS    = 'list_events';
    public const TOOL_EVENT     = 'get_event';

    /** Agendas visibles : `{id, nom, principal}`. Lève McpException. */
    public static function listCalendars(McpHttpClient $client, string $accountEmail): array
    {
        $payload = self::payload($client->callTool(self::TOOL_CALENDARS, ['pageSize' => 50]));
        return self::calendarRows($payload, $accountEmail);
    }

    /** @return list<array{id:string,nom:string,principal:bool}> Pure. */
    public static function calendarRows(array $payload, string $accountEmail): array
    {
        $out = [];
        foreach ((array)($payload['calendars'] ?? []) as $c) {
            $id = is_array($c) ? (string)($c['id'] ?? '') : '';
            if ($id === '') {
                continue;
            }
            $out[] = [
                'id'        => $id,
                'nom'       => (string)($c['summary'] ?? $id),
                // L'agenda principal porte l'adresse du compte.
                'principal' => $accountEmail !== '' && strcasecmp($id, $accountEmail) === 0,
            ];
        }
        return $out;
    }

    /** Évènements d'une fenêtre, filtre texte facultatif. Lève McpException. */
    public static function searchEvents(
        McpHttpClient $client,
        string $calendarId,
        string $query,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        int $limit,
        string $timeZone
    ): array {
        $payload = self::payload($client->callTool(self::TOOL_EVENTS, self::eventsArgs($calendarId, $query, $from, $to, $limit, $timeZone)));
        return UserCalendarService::eventRows((array)($payload['events'] ?? []), $calendarId);
    }

    /** Arguments de `list_events`. Pure. */
    public static function eventsArgs(string $calendarId, string $query, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit, string $timeZone): array
    {
        $tz   = self::zone($timeZone);
        $args = [
            'startTime' => $from->setTimezone($tz)->format('Y-m-d\TH:i:s'),
            'endTime'   => $to->setTimezone($tz)->format('Y-m-d\TH:i:s'),
            'timeZone'  => $tz->getName(),
            'orderBy'   => 'startTime',
            'pageSize'  => max(1, min(250, $limit)),
        ];
        if ($calendarId !== '' && $calendarId !== 'primary') {
            $args['calendarId'] = $calendarId;
        }
        if (trim($query) !== '') {
            $args['fullText'] = trim($query);
        }
        return $args;
    }

    /** Évènement complet (objet de l'API Calendar v3). Lève McpException. */
    public static function getEvent(McpHttpClient $client, string $calendarId, string $eventId): array
    {
        $args = ['eventId' => $eventId];
        if ($calendarId !== '' && $calendarId !== 'primary') {
            $args['calendarId'] = $calendarId;
        }
        $ev = self::payload($client->callTool(self::TOOL_EVENT, $args));
        if ((string)($ev['id'] ?? '') === '') {
            throw new McpException(McpException::PROTOCOL, 'Évènement absent de la réponse du serveur MCP.');
        }
        return $ev;
    }

    private static function payload(array $result): array
    {
        $err = McpHttpClient::toolError($result);
        if ($err !== null) {
            throw $err;
        }
        return McpHttpClient::toolPayload($result);
    }

    private static function zone(string $timeZone): \DateTimeZone
    {
        try {
            return new \DateTimeZone($timeZone !== '' ? $timeZone : date_default_timezone_get());
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }
}
