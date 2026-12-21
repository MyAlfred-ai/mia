<?php

declare(strict_types=1);

/**
 * Socle des jobs qui réutilisent la logique métier de `ChatController`.
 *
 * Le contrôleur reste la SEULE implémentation de ces générations (image,
 * vidéo, présentation) : la dupliquer dans un handler aurait garanti la
 * divergence. Le job se contente de rebrancher les deux canaux que la logique
 * attend et qui n'existent pas hors requête HTTP :
 *   - `ChatController::setEmitSink()` : les `sseEmit()` partent dans le flux
 *     rejouable du job au lieu d'une connexion ouverte ;
 *   - `LlmAdapterHelpers::setStopProbe()` : `connection_aborted()` renvoie
 *     toujours 0 dans un worker CLI, le bouton Stop serait sans effet.
 *
 * Les deux sont remis à null en `finally` — le worker enchaîne les jobs dans
 * le même process, une sonde oubliée arrêterait le job suivant. Même règle
 * pour la source du texte vu au clic Stop (`setStopTextSource()` : la réponse
 * enregistrée s'arrête là où l'écran s'est arrêté).
 */
abstract class ChatJob implements JobHandler
{
    public function run(array $payload, JobContext $ctx): array
    {
        ChatController::setEmitSink(static function (array $event) use ($ctx): void {
            $ctx->emit($event);
        });
        LlmAdapterHelpers::setStopProbe(static fn(): bool => $ctx->shouldStop());
        ChatController::setStopTextSource(static function () use ($ctx): ?string {
            $seq = $ctx->shouldStop() ? $ctx->stopSeq() : null;
            return $seq !== null ? JobQueue::textSeenUpTo($ctx->jobId(), $seq) : null;
        });

        $chat = new ChatController();
        try {
            $result = $this->execute($chat, $payload, $ctx);
        } finally {
            ChatController::setEmitSink(null);
            LlmAdapterHelpers::setStopProbe(null);
            ChatController::setStopTextSource(null);
        }

        // `done` est un évènement du flux ET le résultat stocké : un client
        // attaché en direct le reçoit, un client attaché après coup le relit
        // depuis `result_json`.
        $ctx->emit($result);
        $result = self::resultToKeep($result);

        // Ce qui peut attendre que la réponse soit affichée (titre de la
        // première réponse) : un évènement de plus avant la clôture du flux,
        // et le résultat stocké le reprend pour un client attaché après coup.
        $after = $chat->afterTurn();
        if ($after !== null) {
            $ctx->emit($after);
            $result = $after + $result;
        }

        return $result;
    }

    /**
     * Résultat GARDÉ (`async_jobs.result_json`, purgé après 30 jours) : sans
     * les sources d'une réponse « en direct » (Gemini, Mistral — `web.live`).
     * Leurs conditions interdisent de garder liens, extraits et suggestions de
     * Google : elles ne voyagent que dans le flux du tour, déjà émis (R14). Un
     * client attaché après coup retrouve la réponse, pas ces sources. Pure.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public static function resultToKeep(array $result): array
    {
        if (is_array($result['web'] ?? null) && !empty($result['web']['live'])) {
            unset($result['web']);
        }
        return $result;
    }

    abstract protected function execute(ChatController $chat, array $payload, JobContext $ctx): array;
}
