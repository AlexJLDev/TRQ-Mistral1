<?php
/* ================================================================================
   FICHIERS D'ACTIVITÉ FIT / TCX / GPX → STREAMS TRQ (format identique intervals.icu)

   Utilisé par le push Garmin « Activity Files » (garmin_webhook.php) : Garmin
   notifie un fichier .FIT téléchargeable via callbackURL (dispo 24 h, UNE seule
   fois — 410 ensuite). TRQ le télécharge, le parse et alimente la page d'analyse
   exactement comme une séance intervals.icu : FC, puissance, vitesse, cadence,
   altitude, distance, pente, température, trace GPS — puis tous les calculs
   dérivés (NP, IF, TSS, zones, MMP, tours, W'bal…) sont faits par le pipeline
   existant process_activity()/analyze().

   Format FIT (developer.garmin.com/fit) :
   - entête 12/14 o, puis messages : définitions locales (0x40) et données ;
   - horodatage FIT = unix - 631065600 (01/01/1990 - 1 s) ;
   - messages utiles : record = 20 (1 Hz), lap = 19, session = 18 ;
   - champs record utilisés : 0/1 lat/lon (semi-cercles), 2 altitude (×5, +500),
     3 FC, 4 cadence (rpm), 5 distance (×100 m), 6 vitesse (×1000 m/s —
     vérifié sur un vrai FIT : 67,53 km / 2h21 = 28,5 km/h réels, valeur brute ≈ 7 930),
     7 puissance, 9 pente (×100 %), 13 température, 73 vitesse enrichie,
     78 altitude enrichie, 253 timestamp ;
   - message event = 21 : changements de vitesse Di2 — events 42 (front_gear_change) /
     43 (rear_gear_change), data uint32 « gear_change_data » = rear_gear_num (bits 0-7),
     rear_gear/dents (8-15), front_gear_num (16-23), front_gear/dents (24-31) — layout
     officiel FIT SDK (ex. 604050948 → rear_gear_num 4, rear_gear 22, front_gear_num 1,
     front_gear 36) ; l'Edge sans transmission déclarée n'écrit QUE les numéros ; certains appareils
     (ex. Edge + app Connect IQ « Shifting ») les écrivent aussi en champs développeur
     (message 206 + définitions avec flag dev, champ nommé front_gear/rear_gear).
   ================================================================================ */

const FIT_EPOCH_UNIX = 631065600;
const FIT_TYPE_SIZES = [0 => 1, 1 => 1, 2 => 1, 7 => 0, 131 => 2, 132 => 2, 133 => 4, 134 => 4, 136 => 4, 137 => 8, 10 => 1, 139 => 2, 140 => 4, 141 => 4, 13 => 1];

/** Ajoute une valeur au stream $k à l'index $i — tableaux 1 Hz contigus, les trous sont comblés avec la dernière valeur connue (pause, perte de signal). */
function fit_stream_put(array &$S, string $k, int $i, $v, $pad = 0): void {
    if ($v === null || $i < 0) return;
    if (!isset($S[$k]) || !is_array($S[$k])) $S[$k] = [];
    $c = count($S[$k]);
    while ($c < $i) { $S[$k][] = $c > 0 ? $S[$k][$c - 1] : $pad; $c++; }
    if ($c === $i) $S[$k][] = $v;
    else $S[$k][$i] = $v;
}

/** Décode la 1re valeur d'un champ FIT (types de base officiels ; sentinelles « invalides » → null). */
function fit_read_value(string $raw, int $btype, bool $be) {
    $sz = FIT_TYPE_SIZES[$btype] ?? 0;
    if ($sz === 0 || strlen($raw) < $sz) return null;         // string (7) + types inconnus ignorés
    $x = match ($btype) {
        1           => unpack('c', $raw)[1],
        0, 2, 10, 13 => unpack('C', $raw)[1],   // 0 = enum : encodé comme un uint8 (event, sport…)
        131         => (($v = unpack($be ? 'n' : 'v', $raw)[1]) >= 32768 ? $v - 65536 : $v),
        132, 139    => unpack($be ? 'n' : 'v', $raw)[1],
        133         => (($v = unpack($be ? 'N' : 'V', $raw)[1]) >= 2147483648 ? $v - 4294967296 : $v),
        134, 140, 141 => unpack($be ? 'N' : 'V', $raw)[1],
        136         => unpack('f', $raw)[1],
        137         => unpack('e', $raw)[1],
        default     => null,
    };
    if ($x === 0x7F || $x === 0x7FFF || $x === 0x7FFFFFFF || $x === 0xFF || $x === 0xFFFF || $x === 0xFFFFFFFF) return null;
    return $x;
}

/** Finalise des streams : lat+lng → latlng (report de la dernière position connue, comme intervals.icu). */
function fit_finalize_streams(array $S): array {
    if (!empty($S['lat']) && !empty($S['lng'])) $S['latlng'] = normalize_latlng(['data' => $S['lat'], 'data2' => $S['lng']]);
    unset($S['lat'], $S['lng']);
    foreach ($S as $k => $arr) if (is_array($arr) && !count($arr)) unset($S[$k]);
    return $S;
}

/** Convertit des horaires unix de tours en définitions [start,end,label,is_work,source] (indices de streams). */
function fit_lap_defs(array $lapsUnix, int $t0, int $total): array {
    $defs = [];
    if ($t0 <= 0 || count($lapsUnix) < 2) return $defs;
    sort($lapsUnix);
    /* $lapsUnix accepte des scalaires (unix) ou des paires [start, end] (message lap FIT) */
    $idxs = array_values(array_unique(array_map(fn($t) => max(0, (int)((is_array($t) ? $t[0] : $t) - $t0)), $lapsUnix)));
    sort($idxs);
    for ($k = 0; $k < count($idxs); $k++) {
        $s = $idxs[$k];
        $e = ($k + 1 < count($idxs) ? $idxs[$k + 1] : $total) - 1;
        if ($e - $s >= 5) $defs[] = ['start' => $s, 'end' => $e, 'label' => 'Tour ' . ($k + 1), 'is_work' => 1, 'source' => 'garmin'];
    }
    return $defs;
}

/** Parse un fichier .FIT binaire → [streams, tours] (messages record 20, lap 19). */
function fit_parse_streams(string $bin): array {
    $len = strlen($bin);
    if ($len < 14 || substr($bin, 8, 4) !== '.FIT') return [[], []];
    $hdrSize = ord($bin[0]);
    if ($hdrSize < 12 || $hdrSize > 16) return [[], []];
    $dataSize = unpack('V', substr($bin, 4, 4))[1];
    $end = min($len, $hdrSize + $dataSize);
    $p = $hdrSize;

    $defs = [];              // type local => ['num', 'be', 'fields' => [[num, size, baseType]], 'dev' => [[num, size, devIdx]]]
    $devDefs = [];           // [developer_data_index][field_definition_number] => ['name', 'btype'] (message 206)
    $lastTs = 0; $t0 = null;
    $S = [];
    $lapsUnix = [];
    $evSeen = [];            // histogramme des types d'event vus (message 21) — pour le testeur Diagnostic

    while ($p < $end) {
        $hb = ord($bin[$p++]);
        /* Header d'enregistrement (spec FIT rev 1.8/2.x §4.1) :
           - bit 7 (0x80) = 1 → header « timestamp compressé » (DATA seulement : local 2 bits + offset 5 bits) ;
           - bit 7 = 0 → header normal : bit 6 (0x40) = 1 → DEFINITION, bit 5 (0x20) = champs développeur,
             bits 0-3 = numéro de message local. */
        $isDef = false; $dev = false; $local = 0; $tsOff = null;
        if ($hb & 0x80) { $local = ($hb & 0x60) >> 5; $tsOff = $hb & 0x1F; }
        else            { $isDef = ($hb & 0x40) !== 0; $dev = ($hb & 0x20) !== 0; $local = $hb & 0x0F; }

        if ($isDef) {
            if ($p + 5 > $end) break;
            $arch = ord($bin[$p + 1]);
            $gnum = unpack($arch ? 'n' : 'v', substr($bin, $p + 2, 2))[1];
            $nf = ord($bin[$p + 4]);
            $p += 5;
            if ($p + 3 * $nf > $end) break;
            $fields = [];
            for ($i = 0; $i < $nf; $i++) { $fields[] = [ord($bin[$p]), ord($bin[$p + 1]), ord($bin[$p + 2])]; $p += 3; }
            $devFields = [];
            if ($dev) {                                  // champs développeur : 3 o chacun = [num u8, size u8, devIdx u8]
                if ($p >= $end) break;
                $nd = ord($bin[$p++]);
                if ($p + 3 * $nd > $end) break;
                for ($k = 0; $k < $nd; $k++) {
                    $devFields[] = [ord($bin[$p]), ord($bin[$p + 1]), ord($bin[$p + 2])];
                    $p += 3;
                }
            }
            $defs[$local] = ['num' => $gnum, 'be' => (bool)$arch, 'fields' => $fields, 'dev' => $devFields];
            continue;
        }

        $d = $defs[$local] ?? null;
        if (!$d) break;                                  // données sans définition → fichier incohérent
        $ts = ($tsOff !== null && $lastTs > 0) ? $lastTs + $tsOff : null;
        $vals = []; $raws = [];
        foreach ($d['fields'] as [$fnum, $fsize, $btype]) {
            /* Header compressé : le champ timestamp (253) est OMIS du payload — le temps
               vient de l'offset 5 bits du header ; les autres champs suivent la définition. */
            if ($tsOff !== null && $fnum === 253) continue;
            if ($p + $fsize > $end) { $p = $end; break 2; }
            $raws[$fnum] = substr($bin, $p, $fsize);
            $vals[$fnum] = fit_read_value($raws[$fnum], $btype, $d['be']);
            $p += $fsize;
        }
        /* Champs développeur (données constructeur — ex. vitesses Di2 du Edge 1030) : lus juste
           après les champs standard du même message. La taille vient de la définition (où le
           « base type » de la spec n'est pas stocké — le type réel vient du registre 206) ;
           on avance TOUJOURS de la taille déclarée, même si le champ est inconnu. */
        $devVals = [];
        foreach ($d['dev'] ?? [] as [$dvNum, $dvSz, $dvIdx]) {
            if ($dvSz <= 0 || $p + $dvSz > $end) { $p = $end; break 2; }
            $dvRaw = substr($bin, $p, $dvSz);
            $p += $dvSz;
            $reg = $devDefs[$dvIdx][$dvNum] ?? null;
            if (!$reg || ($reg['name'] ?? '') === '') continue;
            $dv = fit_read_value($dvRaw, (int)$reg['btype'], $d['be']);
            if ($dv !== null && $dv > 0) $devVals[$reg['name']] = $dv;
        }
        if (!empty($vals[253])) {                        // 0 = jamais un vrai timestamp (epoch 1989) -> ignoré
            $lastTs = FIT_EPOCH_UNIX + (int)$vals[253]; $ts = $lastTs;
        }

        $gnum = $d['num'];
        if ($gnum === 206) {                             // définition de champ développeur : nom + type
            $dvIdx = $vals[0] ?? null;
            $dvNum = $vals[1] ?? null;
            if ($dvIdx !== null && $dvNum !== null) {
                $devDefs[$dvIdx][$dvNum] = [
                    'name'  => strtolower(trim(explode("\0", (string)($raws[3] ?? ''))[0])),
                    'btype' => $vals[2] ?? 2,
                ];
            }
        } elseif ($gnum === 20) {                              // record (1 Hz)
            if ($ts === null) { if ($lastTs > 0) $ts = $lastTs; else continue; }
            if ($t0 === null) $t0 = $ts;
            $i = $ts - $t0;
            if ($i < 0 || $i > 90000) continue;          // > 25 h : corrompu
            fit_stream_put($S, 'time', $i, (float)$i);
            fit_stream_put($S, 'heartrate', $i, isset($vals[3]) ? (float)$vals[3] : null);
            fit_stream_put($S, 'cadence', $i, isset($vals[4]) ? (float)$vals[4] : null);
            fit_stream_put($S, 'watts', $i, isset($vals[7]) ? (float)$vals[7] : null);
            $spd = $vals[73] ?? ($vals[6] ?? null);
            fit_stream_put($S, 'velocity_smooth', $i, $spd !== null ? $spd / 1000 : null);
            $alt = $vals[78] ?? ($vals[2] ?? null);
            fit_stream_put($S, 'altitude', $i, $alt !== null ? $alt / 5 - 500 : null);
            fit_stream_put($S, 'distance', $i, isset($vals[5]) ? $vals[5] / 100 : null);
            fit_stream_put($S, 'grade', $i, isset($vals[9]) ? $vals[9] / 100 : null);
            fit_stream_put($S, 'temp', $i, isset($vals[13]) ? (float)$vals[13] : null);
            fit_stream_put($S, 'lat', $i, isset($vals[0]) ? $vals[0] * 180.0 / 2147483648.0 : null);
            fit_stream_put($S, 'lng', $i, isset($vals[1]) ? $vals[1] * 180.0 / 2147483648.0 : null);
            /* Vitesses Di2 en champs développeur (noms vus dans les FIT Edge : front_gear / rear_gear) */
            foreach ($devVals as $nm => $dv) {
                if (!str_contains($nm, 'gear')) continue;
                if (str_contains($nm, 'front'))      fit_stream_put($S, 'front_gear', $i, (float)$dv, 0);
                elseif (str_contains($nm, 'rear'))   fit_stream_put($S, 'rear_gear', $i, (float)$dv, 0);
            }
        } elseif ($gnum === 19 && $ts !== null) {        // lap
            $lapsUnix[] = isset($vals[2]) && $vals[2] !== null ? FIT_EPOCH_UNIX + (int)$vals[2] : $ts;
        } elseif ($gnum === 21 && $ts !== null) {        // event (profil FIT officiel)
            $ev = $vals[0] ?? null;
            if ($ev !== null) $evSeen[(int)$ev] = ($evSeen[(int)$ev] ?? 0) + 1;
            /* 42 = front_gear_change, 43 = rear_gear_change (Event enum) : le data uint32
               (field 3, « gear_change_data ») porte l'état complet — layout OFFICIEL (FIT SDK,
               ex. 604050948 = 0x24011604 : rear_gear_num 4, rear_gear 22 dents,
               front_gear_num 1, front_gear 36 dents) : bits 0-7 rear_gear_num, 8-15 rear_gear
               (dents), 16-23 front_gear_num, 24-31 front_gear (dents). L'ancien mapping
               (0-7 « front », 16-23 « rear ») INVERSAIT les deux canaux — d'où des combos
               « 6x2 » absurdes à la place de 2x6. L'Edge 1030 sans transmission déclarée
               n'écrit que les numéros (dents = 0) : on retombe alors sur les positions, et
               l'analyse bascule toute seule en mode « index ». */
            if ($ev === 42 || $ev === 43) {
                $d32 = $vals[3] ?? null;
                $d16 = $vals[2] ?? null;
                if ($t0 === null) $t0 = $ts;
                $i = max(0, $ts - $t0);
                if ($i <= 90000) {
                    if ($d32 !== null && $d32 > 0) {
                        $rgNum = $d32 & 0xFF;         $rgDents = ($d32 >> 8) & 0xFF;
                        $fgNum = ($d32 >> 16) & 0xFF; $fgDents = ($d32 >> 24) & 0xFF;
                        /* dents retenues si les DEUX canaux en portent de plausibles
                           (plateau >= 20, pignon >= 9) ; sinon positions d'index */
                        if ($fgDents >= 20 && $fgDents < 255 && $rgDents >= 9 && $rgDents < 255) { $fg = $fgDents; $rg = $rgDents; }
                        else { $fg = $fgNum; $rg = $rgNum; }
                        if ($fg > 0 && $fg < 255) fit_stream_put($S, 'front_gear', $i, (float)$fg, 0);
                        if ($rg > 0 && $rg < 255) fit_stream_put($S, 'rear_gear', $i, (float)$rg, 0);
                    } elseif ($d16 !== null && $d16 > 0) {
                        fit_stream_put($S, $ev === 42 ? 'front_gear' : 'rear_gear', $i, (float)$d16, 0);
                    }
                }
            }
        }
    }
    $S = fit_finalize_streams($S);
    $total = stream_length($S);
    return [$S, fit_lap_defs($lapsUnix, (int)$t0, $total), $evSeen];
}

/** Parse un fichier .TCX (fallback rare) → [streams, tours]. */
function tcx_parse_streams(string $xml): array {
    $x = @simplexml_load_string($xml);
    if (!$x) return [[], []];
    $S = []; $t0 = null; $prevD = null; $prevI = 0;
    foreach ($x->xpath('//*[local-name()="Trackpoint"]') as $tp) {
        $ts = $tp->xpath('*[local-name()="Time"]');
        $t = $ts ? strtotime((string)$ts[0]) : false;
        if (!$t) continue;
        if ($t0 === null) $t0 = $t;
        $i = max(0, $t - $t0);
        $hr = $tp->xpath('*[local-name()="HeartRateBpm"]/*[local-name()="Value"]');
        fit_stream_put($S, 'heartrate', $i, $hr ? (float)(string)$hr[0] : null);
        $dist = $tp->xpath('*[local-name()="DistanceMeters"]');
        $d = $dist ? (float)(string)$dist[0] : null;
        fit_stream_put($S, 'distance', $i, $d);
        fit_stream_put($S, 'velocity_smooth', $i, ($d !== null && $prevD !== null && $i > $prevI) ? ($d - $prevD) / ($i - $prevI) : null);
        $prevD = $d; $prevI = $i;
        $alt = $tp->xpath('*[local-name()="AltitudeMeters"]');
        fit_stream_put($S, 'altitude', $i, $alt ? (float)(string)$alt[0] : null);
        $cad = $tp->xpath('*[local-name()="Cadence"]');
        fit_stream_put($S, 'cadence', $i, $cad ? (float)(string)$cad[0] : null);
        $w = $tp->xpath('.//*[local-name()="Watts"]');
        fit_stream_put($S, 'watts', $i, $w ? (float)(string)$w[0] : null);
        $pos = $tp->xpath('*[local-name()="Position"]');
        if ($pos) {
            $la = $pos[0]->xpath('*[local-name()="LatitudeDegrees"]');
            $lo = $pos[0]->xpath('*[local-name()="LongitudeDegrees"]');
            fit_stream_put($S, 'lat', $i, $la ? (float)(string)$la[0] : null);
            fit_stream_put($S, 'lng', $i, $lo ? (float)(string)$lo[0] : null);
        }
        fit_stream_put($S, 'time', $i, (float)$i);
    }
    $S = fit_finalize_streams($S);
    return [$S, []];
}

/** Parse un fichier .GPX (fallback très rare — pas de FC/capteurs) → [streams, tours]. */
function fit_haversine(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $r = deg2rad($lat2 - $lat1);
    $s = deg2rad($lng2 - $lng1);
    $a = sin($r / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($s / 2) ** 2;
    return 6371000.0 * 2 * atan2(sqrt($a), sqrt(1 - $a));   // mètres
}
function gpx_parse_streams(string $xml): array {
    $x = @simplexml_load_string($xml);
    if (!$x) return [[], []];
    $S = []; $t0 = null; $prevD = 0.0; $pLat = null; $pLng = null; $prevI = 0;
    foreach ($x->xpath('//*[local-name()="trkpt"]') as $pt) {
        $ts = $pt->xpath('*[local-name()="time"]');
        $t = $ts ? strtotime((string)$ts[0]) : false;
        if (!$t) continue;
        if ($t0 === null) $t0 = $t;
        $i = max(0, $t - $t0);
        $lat = isset($pt['lat']) ? (float)(string)$pt['lat'] : null;
        $lng = isset($pt['lon']) ? (float)(string)$pt['lon'] : null;
        fit_stream_put($S, 'lat', $i, $lat);
        fit_stream_put($S, 'lng', $i, $lng);
        if ($lat !== null && $lng !== null && $pLat !== null) {
            $prevD += fit_haversine($pLat, $pLng, $lat, $lng);
            fit_stream_put($S, 'velocity_smooth', $i, $i > $prevI ? ($prevD - ($S['distance'][$prevI] ?? 0.0)) / ($i - $prevI) : null);
        }
        $prevI = $i; $pLat = $lat; $pLng = $lng;
        $ele = $pt->xpath('*[local-name()="ele"]');
        fit_stream_put($S, 'altitude', $i, $ele ? (float)(string)$ele[0] : null);
        fit_stream_put($S, 'time', $i, (float)$i);
        fit_stream_put($S, 'distance', $i, $prevD);
    }
    $S = fit_finalize_streams($S);
    return [$S, []];
}
