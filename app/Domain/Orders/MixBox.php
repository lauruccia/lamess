<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use App\Models\Product;

/**
 * Box componibile: un prodotto (es. «Box Tisane Mista 200 pz») con un numero fisso di scatole, che il cliente riempie
 * scegliendo quante scatole di ogni gusto. La composizione è una mappa id prodotto «scatola» => numero di scatole,
 * riferita a tutta la quantità della riga: 2 box da 10 scatole = 20 scatole in tutto.
 *
 * Nel carrello e negli abbonamenti le composizioni stanno accanto alle righe, con la stessa chiave del prezzo:
 * «me:{id prodotto}» per chi ordina, «{id destinatario}:{id prodotto}» per l'ordine per conto di altri.
 */
final class MixBox
{
    /** Ripulisce una composizione arrivata dal modulo o dalla sessione. @return array<int,int> id scatola => scatole (> 0) */
    public static function normalize(mixed $raw): array
    {
        $out = [];
        foreach ((array) $raw as $id => $n) {
            if (is_numeric($id) && is_numeric($n) && (int) $n > 0) {
                $out[(int) $id] = ($out[(int) $id] ?? 0) + (int) $n;
            }
        }
        ksort($out);

        return $out;
    }

    /** Somma due composizioni (stessa box aggiunta più volte). @return array<int,int> */
    public static function merge(array $a, array $b): array
    {
        $out = self::normalize($a);
        foreach (self::normalize($b) as $id => $n) {
            $out[$id] = ($out[$id] ?? 0) + $n;
        }

        return self::normalize($out);
    }

    /** Scatole in tutto nella composizione. */
    public static function boxes(array $mix): int
    {
        return array_sum(self::normalize($mix));
    }

    /** Perché la composizione non va bene per $qty box di questo prodotto (null = va bene). */
    public static function problem(Product $p, array $mix, int $qty): ?string
    {
        if (! $p->isMix()) {
            return null;
        }
        $mix = self::normalize($mix);
        $want = (int) $p->mix_boxes * max(1, $qty);
        if ($mix === []) {
            return "«{$p->name}»: scegli i gusti da mettere nella box.";
        }
        if (array_diff(array_keys($mix), $p->mixChoiceIds()) !== []) {
            return "«{$p->name}»: uno dei gusti scelti non è più disponibile, ricomponi la box.";
        }
        $have = self::boxes($mix);
        if ($have !== $want) {
            return "«{$p->name}»: la box contiene {$want} scatole, ne hai scelte {$have}.";
        }

        return null;
    }

    /**
     * Fotografia della composizione da salvare con l'ordine (resta leggibile anche se poi i prodotti cambiano nome).
     *
     * @param  array<int,Product>|\ArrayAccess<int,Product>  $choices  scatole indicizzate per id
     * @return list<array{product_id:int, sku:?string, name:string, boxes:int}>
     */
    public static function snapshot(array $mix, iterable $choices): array
    {
        $byId = [];
        foreach ($choices as $c) {
            $byId[$c->id] = $c;
        }
        $out = [];
        foreach (self::normalize($mix) as $id => $n) {
            $c = $byId[$id] ?? null;
            $out[] = ['product_id' => $id, 'sku' => $c?->sku, 'name' => $c?->name ?? "Prodotto #{$id}", 'boxes' => $n];
        }
        usort($out, fn ($a, $b) => $b['boxes'] <=> $a['boxes'] ?: strcmp($a['name'], $b['name']));

        return $out;
    }

    /** Composizione salvata in una riga di testo: «3 × Camomilla, 2 × Detox». Null se vuota. */
    public static function summary(array $snapshot): ?string
    {
        $parts = [];
        foreach ($snapshot as $row) {
            if ((int) ($row['boxes'] ?? 0) > 0) {
                $parts[] = (int) $row['boxes'].' × '.($row['name'] ?? '');
            }
        }

        return $parts === [] ? null : implode(', ', $parts);
    }
}
