<?php
/**
 * Label sizes, shared by "Labels afdrukken" (modules/labels/index.php) and
 * "Scannen en labelen" (modules/labels/stick.php). The exact measurements are in print.php.
 */

/** @return array<string, array<string, string>> group => [format => name on screen] */
function labelFormats(): array {
    return [
        '— Losse labels (labelprinter) —' => [
            'small'         => 'Klein (38×25mm) — Brother / generiek',
            'medium'        => 'Middel (62×29mm) — Brother QL standaard',
            'large'         => 'Groot (89×36mm) — Zebra / generiek',
            'dymo_small'    => 'Dymo 11354 (57×32mm)',
            'dymo_medium'   => 'Dymo 99010 (89×28mm)',
            'dymo_99012'    => 'Dymo 99012 / 99017 (36×89mm rol, automatisch gedraaid)',
            'dymo_11355'    => 'Dymo 11355 (19×51mm rol, automatisch gedraaid) — minimalistisch: alleen assetnummer + code',
            'brother_small' => 'Brother DK-11201 (29×62mm)',
            'zebra_50x25'   => 'Zebra (50×25mm)',
            'custom'        => '⚙️ Aangepast formaat...',
        ],
        '— A4 labelvel — Avery Zweckform —' => [
            'avery_l7160' => 'Avery L7160 — 21 labels (63.5×38.1mm)',
            'avery_l7159' => 'Avery L7159 — 24 labels (63.5×33.9mm)',
            'avery_l7162' => 'Avery L7162 — 16 labels (99.1×33.9mm)',
            'avery_l7163' => 'Avery L7163 — 14 labels (99.1×38.1mm)',
            'avery_l7165' => 'Avery L7165 — 8 labels (99.1×67.7mm)',
            'avery_l7166' => 'Avery L7166 — 6 labels (99.1×93.1mm)',
            'avery_l7173' => 'Avery L7173 — 40 labels (48.5×25.4mm)',
            'avery_l7636' => 'Avery L7636 — 36 labels (48.9×29.6mm)',
        ],
        '— A4 labelvel — Hema / generiek —' => [
            'a4_10'  => 'A4 — 10 labels per vel (99×57mm)',
            'a4_21'  => 'A4 — 21 labels per vel (70×42mm)',
            'a4_24'  => 'A4 — 24 labels per vel (66×34mm)',
            'a4_40'  => 'A4 — 40 labels per vel (48×25mm)',
            'a4_65'  => 'A4 — 65 labels per vel (38×21mm) — minimalistisch: alleen assetnummer + code',
        ],
        // Op verzoek van Ton (2026-09-19): een Fichero Mini Pocket Printer type 5836,
        // een Bluetooth-labelprinter die alleen via zijn eigen telefoon-app bediend
        // kan worden (geen officiële koppel-API). Dit "formaat" genereert daarom geen
        // printbare pagina zoals de andere formaten, maar losse PNG-afbeeldingen die
        // je zelf in de Fichero-app importeert -- zie modules/labels/export_image.php.
        '— Bluetooth pocket-printer (losse PNG-afbeelding) —' => [
            'fichero_5836' => 'Fichero Mini Pocket Printer 5836 (30×14mm) — genereert een PNG per label',
        ],
    ];
}

/** Number of extra fields that fit on each format. */
function labelMaxFields(): array {
    return [
        'small'         => 2,
        'medium'        => 4,
        'large'         => 6,
        'dymo_small'    => 4,
        'dymo_medium'   => 3,
        'dymo_99012'    => 6,
        // Dymo 11355 is bewust het "minimalistische" formaat: alleen assetnummer +
        // code (QR of streepjescode), geen ruimte voor extra velden.
        'dymo_11355'    => 0,
        'brother_small' => 5,
        'zebra_50x25'   => 2,
        'custom'        => 6,
        'avery_l7160'   => 7,
        'avery_l7159'   => 6,
        'avery_l7162'   => 5,
        'avery_l7163'   => 6,
        'avery_l7165'   => 8,
        'avery_l7166'   => 9,
        'avery_l7173'   => 4,
        'avery_l7636'   => 5,
        'a4_10'         => 9,
        'a4_21'         => 7,
        'a4_24'         => 6,
        'a4_40'         => 4,
        // Op verzoek van Ton (2026-09-22): na een echte testprint bleek de QR-code
        // op dit formaat (38,1x21,2mm -- zelfs kleiner dan de Dymo 11355 hierboven)
        // te klein/dicht om te scannen zodra er ook nog extra velden bij stonden.
        // Nu -- net als bij Dymo 11355/Fichero -- bewust minimalistisch: alleen
        // assetnummer + code. Zie export_pdf.php/print.php voor de bijbehorende
        // lay-out-aanpassing (gestapeld, code krijgt het grootste deel van de
        // labelhoogte i.p.v. een smalle kolom naast de tekst).
        'a4_65'         => 0,
        // Bewust minimalistisch, net als de Dymo 11355 hierboven -- 30x14mm is
        // fysiek te klein voor meer dan assetnummer + code.
        'fichero_5836'  => 0,
    ];
}
