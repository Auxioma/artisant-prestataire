<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Symfony\Component\HttpFoundation\ParameterBag;

/**
 * Lecture tolérante d'un entier de requête. Depuis Symfony 8, ParameterBag::getInt() lève une erreur 400 dès que la
 * valeur n'est pas un entier — y compris la chaîne vide d'un filtre « Toutes les périodes », d'un champ laissé vide ou
 * d'un « ?page= » bricolé. Ici : valeur absente, vide ou invalide → valeur par défaut (même défaut que getInt : 0).
 */
final class RequestValue
{
    public static function int(ParameterBag $bag, string $key, int $default = 0): int
    {
        $value = $bag->all()[$key] ?? null;
        if (\is_int($value)) {
            return $value;
        }
        if (!\is_string($value)) {
            return $default;
        }
        $int = filter_var(trim($value), \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE);

        return \is_int($int) ? $int : $default;
    }
}
