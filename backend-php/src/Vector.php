<?php
declare(strict_types=1);

namespace App;

/**
 * Vector math helpers for comparing face embeddings.
 */
final class Vector
{
    /**
     * Cosine similarity between two equal-length float vectors.
     * InsightFace embeddings are already L2-normalised, so this is just a dot
     * product, but we normalise defensively to stay correct for any input.
     *
     * @param float[] $a
     * @param float[] $b
     */
    public static function cosine(array $a, array $b): float
    {
        $n = count($a);
        if ($n === 0 || $n !== count($b)) {
            return -1.0;
        }
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $dot += $a[$i] * $b[$i];
            $na  += $a[$i] * $a[$i];
            $nb  += $b[$i] * $b[$i];
        }
        if ($na <= 0.0 || $nb <= 0.0) {
            return -1.0;
        }
        return $dot / (sqrt($na) * sqrt($nb));
    }
}
