<?php

/**
 * Imprime las dos tablas de la referencia:
 *
 *   1. los DATOS DE ENTRADA con todos sus valores posibles (la equivalencia)
 *   2. las 17 CONDICIONES, con la ruta, el valor que espera y el diagnóstico
 *
 * Sólo LEE: no toca la base ni la API.
 *
 *   php z-eleven-labs/tools/ver_tabla_condiciones.php          (tablas en consola)
 *   php z-eleven-labs/tools/ver_tabla_condiciones.php --md     (markdown)
 */

require __DIR__.'/../referencia_razon_finalizacion.php';

$markdown = in_array('--md', $argv, true);
$campos = RazonFinalizacionReferencia::campos();
$condiciones = RazonFinalizacionReferencia::tabla();
$motivoSistema = 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE';

if ($markdown) {
    echo "### De dónde sale cada dato (equivalencias)\n\n";

    foreach ($campos as $clave => $campo) {
        printf("**`%s`** · %s\n\n", $campo['ruta'], $campo['de_quien']);
        echo "| Valor | Qué significa |\n|---|---|\n";

        foreach ($campo['valores'] as $valor => $significado) {
            $mostrar = match (true) {
                $valor === '' => '(vacío)',
                in_array($valor, $campo['descriptivos'], true) => $valor,
                default => '"' . $valor . '"',
            };

            printf("| `%s` | %s |\n", $mostrar, $significado);
        }

        echo "\n";
    }

    echo "### Las 17 condiciones, en orden\n\n";
    echo "| # | Ruta del JSON | Equivalencia (qué valor espera) | Qué se sospecha | Razón | Origen | Téc. | Mala señal |\n";
    echo "|---|---|---|---|---|---|---|---|\n";

    foreach ($condiciones as $c) {
        $razon = $c['razon'] === null ? 'motivo de sistema (`'.$motivoSistema.'`)' : '`'.$c['razon'].'`';

        printf(
            "| %d | `%s` | `%s` | %s | %s | %s | %s | %s |\n",
            $c['id'],
            str_replace('|', '\|', $c['ruta']),
            str_replace('|', '\|', $c['valores']),
            $c['sospecha'],
            $razon,
            $c['origen'] === '' ? '—' : $c['origen'],
            $c['tecnico'] === '' ? '—' : $c['tecnico'],
            $c['mala_senal'] === '1' ? '1' : '—'
        );
    }

    exit(0);
}

printf("== DATOS DE ENTRADA (equivalencias) ==\n\n");

foreach ($campos as $campo) {
    printf("%s\n  %s\n", $campo['ruta'], $campo['de_quien']);

    foreach ($campo['valores'] as $valor => $significado) {
        $mostrar = match (true) {
            $valor === '' => '(vacío)',
            in_array($valor, $campo['descriptivos'], true) => $valor,
            default => '"' . $valor . '"',
        };

        printf("    %-58s %s\n", $mostrar, $significado);
    }

    echo "\n";
}

printf("== LAS 17 CONDICIONES ==\n\n");

foreach ($condiciones as $c) {
    printf(
        "#%d  origen %s · técnico %s · mala señal %s\n  ruta:        %s\n  equivalencia: %s\n  sospecha:    %s\n  razón:       %s\n\n",
        $c['id'],
        $c['origen'] === '' ? '—' : $c['origen'],
        $c['tecnico'] === '' ? '—' : $c['tecnico'],
        $c['mala_senal'] === '1' ? '1' : '—',
        $c['ruta'],
        $c['valores'],
        $c['sospecha'],
        $c['razon'] === null ? '(motivo de sistema: '.$motivoSistema.')' : $c['razon']
    );
}
