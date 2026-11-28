<?php
declare(strict_types=1);

/** Single source of truth for units, prices and validation. The browser reads it via GET /api/units. */
final class Units {
    const PRESETS = ['logo', 'sponsor_logos', 'text', 'player_name', 'number', 'badge', 'collar', 'sleeves', 'pattern', 'stripes'];
    const TIERS   = ['2k' => 5, '4k' => 10, '8k' => 20];
    const PER_LAYER = 3;

    public static function all(): array {
        return [
            'unwrap'         => ['label' => 'Convert 3D mockup to 2D', 'code' => null,      'server' => true,  'plugin' => false, 'cost' => ['flat', 20],
                                 'blurb' => 'Flatten a jersey front (and back) into rectangular print panels and strip names, numbers and logos.'],
            'grabber'        => ['label' => 'Grabber',                 'code' => 'UNIT-01', 'server' => true,  'plugin' => false, 'cost' => ['flat', 10],
                                 'blurb' => 'Lift one graphic element out of the image.'],
            'xtract'         => ['label' => 'Xtract',                  'code' => null,      'server' => true,  'plugin' => true,  'cost' => ['flat', 15],
                                 'blurb' => 'One-click background cutout.'],
            'custom_grabber' => ['label' => 'Custom Grabber',          'code' => 'UNIT-04', 'server' => true,  'plugin' => false, 'cost' => ['flat', 15],
                                 'blurb' => 'Describe what to remove. It is erased and the gap is filled in.'],
            'convert2layer'  => ['label' => 'Convert2layer',           'code' => 'UNIT-02', 'server' => true,  'plugin' => true,  'cost' => ['perLayer', self::PER_LAYER],
                                 'blurb' => 'Split a flat image into colour layers and a layered .PSD.'],
            'changecolor'    => ['label' => 'Change Color',            'code' => 'UNIT-03', 'server' => false, 'plugin' => false, 'cost' => ['flat', 0],
                                 'blurb' => 'Swap colours live in your browser. Free.'],
            'upscale'        => ['label' => 'AI Upscaler',             'code' => 'UNIT-05', 'server' => true,  'plugin' => true,  'cost' => ['tier', self::TIERS],
                                 'blurb' => 'Super-resolution to 2K, 4K or 8K.'],
            'vectorize'      => ['label' => 'Vectorizer',              'code' => null,      'server' => true,  'plugin' => true,  'cost' => ['flat', 5],
                                 'blurb' => 'Multi-colour SVG for CorelDRAW and Illustrator.'],
            'fontgen'        => ['label' => 'AI Font Generator',       'code' => 'UNIT-06', 'server' => true,  'plugin' => false, 'cost' => ['flat', 18],
                                 'blurb' => 'Lettering photo to an installable TTF (A–Z, 0–9).'],
            'mockup'         => ['label' => 'AI Mockups',              'code' => null,      'server' => true,  'plugin' => false, 'cost' => ['flat', 5],
                                 'blurb' => 'Place a 2D print panel on a garment template.'],
        ];
    }

    public static function catalog(): array {
        $units = [];
        foreach (self::all() as $key => $u) { $units[] = ['key' => $key] + $u; }
        return ['units' => $units, 'presets' => self::PRESETS, 'maxLayers' => MAX_LAYERS, 'maxPrompt' => MAX_PROMPT];
    }

    public static function cost(string $key, array $p): int {
        [$type, $v] = self::all()[$key]['cost'];
        return match ($type) {
            'flat'     => (int)$v,
            'perLayer' => (int)$v * (int)$p['layers'],
            'tier'     => (int)$v[$p['tier']],
        };
    }

    /** Validates and normalises client params. Throws HttpError(400) on bad input. */
    public static function normalize(string $key, array $p): array {
        switch ($key) {
            case 'grabber':
                if (!in_array($p['preset'] ?? null, self::PRESETS, true)) { throw new HttpError(400, 'Unknown grabber preset'); }
                return ['preset' => $p['preset']];
            case 'custom_grabber':
                $prompt = trim((string)($p['prompt'] ?? ''));
                if ($prompt === '') { throw new HttpError(400, 'Describe what to remove'); }
                if (mb_strlen($prompt) > MAX_PROMPT) { throw new HttpError(400, 'The prompt is limited to ' . MAX_PROMPT . ' characters'); }
                return ['prompt' => $prompt];
            case 'convert2layer':
                $n = (int)($p['layers'] ?? 6);
                if ($n < 2 || $n > MAX_LAYERS) { throw new HttpError(400, 'Layers must be between 2 and ' . MAX_LAYERS); }
                return ['layers' => $n];
            case 'upscale':
                $t = (string)($p['tier'] ?? '2k');
                if (!isset(self::TIERS[$t])) { throw new HttpError(400, 'Output size must be 2k, 4k or 8k'); }
                return ['tier' => $t];
            case 'vectorize':
                return ['color_precision' => max(1, min(8, (int)($p['color_precision'] ?? 6)))];
            case 'fontgen':
                $fam = preg_replace('/[^A-Za-z0-9 _-]/', '', (string)($p['family'] ?? 'MyFont'));
                return ['family' => substr($fam !== '' ? $fam : 'MyFont', 0, 40)];
            case 'mockup':
                if (empty($p['template_path'])) { throw new HttpError(400, 'A garment template image is required'); }
                return ['template_path' => (string)$p['template_path'], 'quad' => null];
            case 'unwrap':
                return empty($p['back_path']) ? [] : ['back_path' => (string)$p['back_path']];
            case 'xtract':
                return [];
        }
        throw new HttpError(400, 'Unknown unit');
    }
}
