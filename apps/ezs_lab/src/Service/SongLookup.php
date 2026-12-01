<?php

namespace EZSLab\Service;

/** Sélection d'une chanson et résolution de sa source, partagées par les catalogues LAB. */
trait SongLookup
{
    /** Exige songs() et $this->audioSources fournis par la classe utilisatrice. */
    private function selectSong(?int $songId): ?array
    {
        $songs = $this->songs();
        if ($songs === []) {
            return null;
        }

        if ($songId !== null) {
            foreach ($songs as $song) {
                if (
                    (int) $song['id'] === $songId
                    || in_array($songId, $song['song_ids'], true)
                ) {
                    return $song;
                }
            }
        }

        return $songs[0];
    }

    /** Résolution depuis l'identité de contenu immuable : ne jamais faire confiance aux anciens chemins absolus en BDD. */
    private function resolveSourcePath(array $song): ?string
    {
        $digest = (string) ($song['audio_sha256'] ?? '');

        return $this->audioSources->findBySha256($digest);
    }
}
