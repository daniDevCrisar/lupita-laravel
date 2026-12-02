<?php

namespace App\Database\Tmp;

use Illuminate\Support\Facades\DB;

class DBTmpLotes
{
    public static function crear($lote_id, $nombre, $comentario, $tipo = 1)
    {
        $usuario_id = auth()->id();
        $sql = "
            INSERT INTO tmp_lotes (
                lote_id,
                usuario_id,
                tipo,
                nombre,
                comentario
            ) VALUES (?, ?, ?, ?, ?)
        ";

        return DB::insert($sql, [
            $lote_id,
            $usuario_id,
            $tipo,
            // nombre = varchar(50) y comentario = varchar(200): se recortan aqui
            // para que ningun llamador rompa el insert con datos largos.
            mb_substr((string) $nombre, 0, 50),
            mb_substr((string) $comentario, 0, 200),
        ]);
    }

    public static function actualizar_procesado($lote_id, $comentario,$procesado )
    {
        $sql = "UPDATE tmp_lotes SET comentario=?, procesado=? WHERE lote_id=?";
        return DB::update($sql, [
            $comentario,
            $procesado,
            $lote_id
        ]);
    }

    public static function lista($pagina)
    {
        $sql="
        SELECT u.nombres as 'user_nombres' ,a.* FROM `tmp_lotes` a
        inner join users u
        on u.id = a.usuario_id
        ";
        $lista=DB::table("tmp_lotes as a")
        ->join("users as u", "u.id", "=", "a.usuario_id")
        ->select("u.nombres as user_nombres",'a.*')
        ->orderBy("a.created_at", "desc")
        ->paginate($pagina)
        ->withQueryString();
        return $lista;
    }

    public static function obtenerCabecera($lote_id)
    {
        $sql = "
        SELECT u.nombres as 'user_nombres' ,a.* FROM `tmp_lotes` a
        inner join users u
        on u.id = a.usuario_id
        WHERE lote_id=?;
        ";
        $res = DB::select($sql, [$lote_id]);
        return $res ? $res[0] : false;
    }

    public static function obtenerConductoresDuplicados($lote_id){
        $sql="SELECT DISTINCT
            NULL as 'sis_id',
            NULL as 'vapi_id',
            conductor,
            telefono,
            1 as 'activo',
            CURRENT_TIMESTAMP as created_at,
            CURRENT_TIMESTAMP AS updated_at
        FROM tmp_lotes_det
        WHERE lote_id=?
        ORDER BY conductor";

        return DB::select($sql, [$lote_id]);
    }

    public static function obtenerTransportistasDuplicados($lote_id){
        $sql="SELECT DISTINCT
            NULL as 'sis_id',
            NULL as 'vapi_id',
            '' as ruc,
            transportista,
            1 as 'activo',
            CURRENT_TIMESTAMP as created_at
        FROM tmp_lotes_det
        WHERE lote_id=?";

        return DB::select($sql, [$lote_id]);
    }

    public static function obtenerRefsDuplicadas($lote_id){
        $sql= "
        SELECT
            lote_id, ref, trt, tlf_conductor, titulo_viaje, placa,
            fin_descargue, inicio_descargue, qr_llegada_destino,
            inicio_ruta,fin_de_carga, inicio_de_carga, presenta_para_carga,
            fecha_despachador , compromiso_carga
        FROM tmp_lotes_ref

        WHERE lote_id = ? and ref !=''

        ";
        return DB::select($sql, [$lote_id]);
    }

    public static function obtenerDetalle($lote_id)
    {
        $sql = "
        SELECT *
        FROM tmp_lotes_det
        WHERE lote_id = ?
        ";
        return DB::select($sql, [$lote_id]);
    }

    public static function existe($lote_id)
    {
        $sql = "
            SELECT 1
            FROM tmp_lotes
            WHERE lote_id = ?
            LIMIT 1
        ";
        return DB::select($sql, [$lote_id]) ? true : false;
    }

    public static function compararNombres($tabla,$campo_1,$campo_2,$omitir_penalizacion = false){
        $cont=1;
        //echo self::similitud( 'sinche roca victor', 'victor daniel sinche roca');
        foreach ($tabla as $row){
            $row_tabla=  $tabla[$cont]??false;
            if ($row_tabla){
                if($row_tabla->$campo_1 == $row->$campo_1 and ($row_tabla->{$campo_2}. $row->$campo_2 != '') ){ //evitar agregar conductores con nombres en blanco
                    $comparar=self::similitud( $row_tabla->{$campo_2}, $row->$campo_2,true,$omitir_penalizacion);
                    if ($comparar >= 80)
                        //echo 'comp:' . $comparar . ' :' . $row_tabla->{$campo_2} . ' * '.  $row->{$campo_2}.  '<br>';
                        if ( strlen($row_tabla->$campo_1) > strlen($row->$campo_1))
                            unset($tabla[$cont-1]);
                        else
                            unset($tabla[$cont]);
                }
            }
            $cont++;
        }
        return array_merge($tabla);
    }


    public static function normalizar($t , $nombres=true) {
        $t = strtoupper($t);
        // $t = iconv('UTF-8', 'ASCII//TRANSLIT', $t); // quita tildes
        // Se cambia iconv por el transliterador de intl: iconv devuelve FALSE y
        // revienta la peticion con cualquier caracter que no sepa convertir (paso
        // con un conductor que traia una 'О' cirilica en el nombre). Este pasa
        // tildes, enie, cirilico y griego a ASCII sin fallar.
        $t = transliterator_transliterate('Any-Latin; Latin-ASCII', $t) ?: $t; // quita tildes

        // Eliminar palabras completas con límites de palabra (\b)
        if ($nombres){
        $t = preg_replace('/[^A-Z0-9 ]/', '', $t); // quita símbolos
        $patron = '/\b(DE|LAS|LOS|LA|EL|Y|E|DEL|AL)\b/';
        $t = preg_replace($patron, '', $t);
        }
        //--------------------------------

        $t = preg_replace('/\s+/', ' ', $t);       // espacios dobles
        return trim($t);
    }

    public static function similitud($a, $b , $nombres = true , $omitir_penalizacion = false) {

        if ($a==$b)return 100; // si son iguales devolver directamente
        $a = self::normalizar($a , $nombres);
        $b = self::normalizar($b , $nombres);
        if ($a==$b)return 100; // si son iguales devolver directamente

        $palabrasA = explode(' ', $a);
        $palabrasB = explode(' ', $b);

        $count_palabrasA = count($palabrasA);
        $count_palabrasB = count($palabrasB);

        // Determinar cuál es el string más largo
        $textoLargo = $count_palabrasA >= $count_palabrasB ? $a : $b;
        $textoCorto = $count_palabrasA < $count_palabrasB ? $a : $b;
        $palabrasCorto = explode(' ', $textoCorto);
        $palabrasLargo = explode(' ', $textoLargo);

        $puntaje = 0;
        foreach ($palabrasCorto as $palabra) {
            if (strpos(' '.$textoLargo.' ', ' '.$palabra.' ') !== false) { // para palabras totalmente exactas ejm adrian y adriana
                $puntaje++;
            }
        }

        //no ejecutar si la diferia del nombre corto con el nombre largo es mas del doble
        if ($nombres and $count_palabrasA != $count_palabrasB and !$omitir_penalizacion) {
            if (count($palabrasCorto) == 3 and count($palabrasLargo) == 4) {
                if ($palabrasCorto[0] . $palabrasCorto[1] . $palabrasCorto[2] === $palabrasLargo[0] . $palabrasLargo[1] . $palabrasLargo[2])
                    $puntaje += 1;
            }


            if ($count_palabrasA + $count_palabrasB != 7 ){ //si l suma es 7 es el unico caso q quede existir de diferencia entre nombres y apellidos sin penalizar
                if ($count_palabrasA > $count_palabrasB){
                    //--------falta comparacion si a es el doble de b
                    if ($count_palabrasA == $count_palabrasB*2){
                        if ($palabrasA[$count_palabrasA/2 -1]!= $palabrasB[$count_palabrasB-1]){
                            $puntaje += 0.5;
                        }
                    }
                    else if ($palabrasA[$count_palabrasA-2]!= $palabrasB[$count_palabrasB-1]) {
                        echo ' / nom ape != nom nom ape /  penalizacion por apellido '. $palabrasA[$count_palabrasA-2] . ' vs' . $palabrasB[$count_palabrasB-1];
                        //echo 'penalizando por apellido: ' . $palabrasA[$count_palabrasA-2] . ' vs ' . $palabrasB[$count_palabrasB-1] . '<br>';
                        $puntaje -= 0.65; // penalizar si el apellido no coincide
                    }
                }
                else{
                    if ($count_palabrasB == $count_palabrasA*2){
                        if ($palabrasA[$count_palabrasB/2 -1]!= $palabrasB[$count_palabrasA-1]){
                            $puntaje += 0.5;
                        }
                    }
                    else if ($palabrasB[$count_palabrasB-2]!= $palabrasA[$count_palabrasA-1]) {
                        echo '/ nom ape != nom nom ape / penalizando por apellido: ' . $palabrasB[$count_palabrasB-2] . ' vs ' . $palabrasA[$count_palabrasA-1] . '<br>';
                        $puntaje -= 0.65; // penalizar si el apellido no coincide
                    }
                }
            }
            else{
                if ($palabrasA[$count_palabrasA-2]!= $palabrasB[$count_palabrasB-2]) {
                    echo '/ nom ape != nom nom  ape ape / penalizando por apellido: ' . $palabrasA[$count_palabrasA-2] . ' vs ' . $palabrasB[$count_palabrasB-2] . '<br>';
                    $puntaje -= 0.65; // penalizar si el apellido no coincide
                }
            }
        }

        return count($palabrasCorto) > 0
            ? round(($puntaje / count($palabrasCorto)) * 100, 2)
            : 100;
    }

    public static function eliminarLote($id)
    {
        //-----------comprobar el estado del lote--------------------
        $sql_estado_lote="select procesado from tmp_lotes where lote_id=?;";
        $estado = DB::select($sql_estado_lote,[$id]);
        if ($estado[0]->procesado==2) return false;

        $sql_llamadas="DELETE FROM llamadas WHERE lote_id=?;";
        $sql_tmp_det ="DELETE FROM tmp_lotes_det WHERE lote_id=?;";

        // Los mensajes de esas llamadas tambien se van. Antes quedaban huerfanos:
        // al reimportar el mismo rango `guardar_mensajes` volvia a insertarlos y la
        // conversacion aparecia duplicada (2026-11-30).
        $sql_mensajes="DELETE m FROM mensajes m INNER JOIN llamadas l ON l.vapi_id = m.vapi_id WHERE l.lote_id=?;";

        $sql_tmp="update tmp_lotes set
                     procesado=2,
                     comentario= CONCAT(comentario, CHAR(10), ?)
                 where lote_id=?;";

        $result['mensajes']= DB::delete($sql_mensajes, [$id]);
        $result['llamadas']= DB::delete($sql_llamadas, [$id]);
        $result['tmp_det']= DB::delete($sql_tmp_det, [$id]);

        $comentario = 'Llamadas Eliminadas: ' . $result['llamadas']
            . ' ,Temporales: ' . $result['tmp_det']
            . ' ,Mensajes: ' . $result['mensajes'];
        $result['tmp']= DB::update($sql_tmp, [$comentario,$id]);

        return $comentario;
    }


}
