<?php
/**
 * Cifra como texto, em dois formatos possíveis no mesmo campo:
 *
 * 1) Simples — acorde entre colchetes antes da sílaba:
 *    "[G]Tudo é [D]perda comparado a [Em]Ti"
 *
 * 2) Com seções (estilo "mapa da música") — blocos nomeados, acorde
 *    numa linha, letra embaixo. Sem lista de mapa separada: a ordem
 *    das seções no mapa é simplesmente a ordem em que elas aparecem
 *    no texto, cada uma pode levar um número de repetição:
 *
 *    [Verso]
 *    nota: Toda banda, dinâmica média
 *    G              Bm   {troca pro tom de Ré aqui}
 *    És a vida,    és o amor
 *
 *    [Refrão (2x)]
 *    ...
 *
 * "nota:" descreve a seção inteira e some pro topo, ao lado do nome da
 * seção. "{texto}" (chaves) é uma tag pequena colada exatamente onde foi
 * digitada, grudada no acorde/palavra ao lado — pra chamar atenção pra um
 * ponto específico (troca de tom, pausa, entrada de instrumento etc.) sem
 * precisar adivinhar a que linha ela se refere. Separar por um espaço do
 * acorde vizinho (senão os dois colam num token só e a linha deixa de ser
 * reconhecida como linha de acorde). Pode aparecer quantas vezes precisar,
 * em qualquer linha.
 *
 * render_chord_chart() detecta automaticamente qual dos dois foi usado
 * (se tem alguma linha "[Seção]" sozinha, é o formato 2) e cai pro
 * formato simples se não achar nenhuma seção.
 *
 * O parse de transposição em si roda no cliente (public/js/chord-transpose.js);
 * aqui só marcamos cada acorde com <span class="chord"> pra o JS achar.
 */

const CHORD_NOTES = ['C', 'C#', 'D', 'D#', 'E', 'F', 'F#', 'G', 'G#', 'A', 'A#', 'B'];
const CHORD_FLAT_TO_SHARP = ['Db' => 'C#', 'Eb' => 'D#', 'Gb' => 'F#', 'Ab' => 'G#', 'Bb' => 'A#'];

/**
 * Transpõe um nome de tom/acorde simples (ex: "D", "Bbm", "F#") em N
 * semitons — usado só pra calcular a "forma" que o violão com capotraste
 * toca (capotraste é por instrumento, não muda o acorde real que os
 * outros músicos leem — ver capo_shape_label()).
 */
function transpose_chord_name(string $note, int $semitones): string {
    if (!preg_match('/^([A-G][#b]?)(.*)$/', trim($note), $m)) return $note;
    $root = CHORD_FLAT_TO_SHARP[$m[1]] ?? $m[1];
    $idx  = array_search($root, CHORD_NOTES, true);
    if ($idx === false) return $note;
    return CHORD_NOTES[($idx - $semitones + 1200) % 12] . $m[2];
}

/**
 * Texto pronto tipo "Sugestão de capotraste: 2ª casa (violão toca como se fosse em C)".
 * Null só se não tiver capo nenhum cadastrado — se tiver capo mas faltar
 * o Tom, ainda mostra a casa do capo (só não dá pra calcular a forma).
 */
function capo_shape_label(?string $keyTone, ?int $capo): ?string {
    if (!$capo) return null;
    if (!$keyTone) return "Sugestão de capotraste: {$capo}ª casa (defina o Tom da música pra calcular a forma)";
    $shape = transpose_chord_name($keyTone, $capo);
    return "Sugestão de capotraste: {$capo}ª casa (violão toca como se fosse em {$shape})";
}

/**
 * Quantos tempos tem um compasso como "6/8" ou "3/4" — pega o numerador,
 * que é como o metrônomo deve contar (acento no 1º tempo de cada grupo).
 */
function time_signature_beats(?string $timeSignature): int {
    if ($timeSignature && preg_match('/^(\d+)/', $timeSignature, $m)) {
        $beats = (int)$m[1];
        if ($beats >= 1 && $beats <= 16) return $beats;
    }
    return 4;
}

const TIME_SIGNATURE_OPTIONS = ['4/4', '3/4', '2/4', '6/8', '12/8'];

/**
 * Uma música é "nova" até ter aparecido no repertório de SONG_NEW_USE_THRESHOLD
 * cultos distintos — conta só culto (não o ensaio-espelho, que duplicaria a
 * contagem já que o repertório é compartilhado entre os dois). Soma sozinho
 * conforme a música vai sendo escalada — exceto se marcada como
 * `known_repertoire`, pra músicas que já são tocadas há tempo mas só estão
 * sendo cadastradas agora no catálogo (sem isso, a contagem começaria do
 * zero e mostraria "nova" indevidamente).
 */
const SONG_NEW_USE_THRESHOLD = 3;

/**
 * Energia da música (agitada/lenta) — pra ajudar a montar repertório rápido
 * seguindo o roteiro comum de culto (abertura agitada, meio lento, oferta
 * livre, pré/pós-palavra ligado ao tema). Cadastrado manualmente (o BPM
 * sozinho engana às vezes), mas pré-sugerido a partir do BPM na hora de
 * cadastrar — a pessoa confirma ou corrige num clique.
 */
const ENERGY_OPTIONS = ['agitada' => '🔥 Agitada', 'lenta' => '🕊️ Lenta'];
const ENERGY_BPM_AGITADA_MIN = 100; // BPM >= isso sugere agitada
const ENERGY_BPM_LENTA_MAX   = 80;  // BPM <= isso sugere lenta — entre os dois, sem sugestão

function suggest_energy_from_bpm(?int $bpm): ?string {
    if (!$bpm) return null;
    if ($bpm >= ENERGY_BPM_AGITADA_MIN) return 'agitada';
    if ($bpm <= ENERGY_BPM_LENTA_MAX) return 'lenta';
    return null;
}

function energy_badge(?string $energy): string {
    if (!isset(ENERGY_OPTIONS[$energy])) return '';
    return '<span class="badge badge-gray" style="font-size:10px">' . ENERGY_OPTIONS[$energy] . '</span>';
}

/** O tema do culto bate com o tema da música (comparação sem acento/caixa)? */
function song_matches_theme(?string $serviceTheme, ?string $themeMain, ?string $themeSecondary): bool {
    $serviceTheme = trim((string)$serviceTheme);
    if ($serviceTheme === '') return false;
    $needle = chart_normalize($serviceTheme);
    $haystack = chart_normalize(trim((string)$themeMain) . ' ' . trim((string)$themeSecondary));
    if ($haystack === ' ' || $haystack === '') return false;
    foreach (preg_split('/[,\s]+/', $needle) as $word) {
        if (mb_strlen($word) >= 4 && str_contains($haystack, $word)) return true;
    }
    return false;
}

/**
 * <option>s do seletor de compasso do metrônomo — valor é a quantidade
 * de tempos (o que o JS usa pra acentuar o 1º tempo de cada grupo).
 */
function render_metronome_beats_options(?string $current): string {
    $current = $current ?: '4/4';
    $html = '';
    foreach (TIME_SIGNATURE_OPTIONS as $ts) {
        $sel = $ts === $current ? ' selected' : '';
        $html .= '<option value="' . time_signature_beats($ts) . '"' . $sel . '>' . $ts . '</option>';
    }
    return $html;
}

/**
 * <option>s do seletor de capotraste (0 a 11), pra usar em qualquer
 * música — não depende de nenhuma sugestão cadastrada.
 */
function render_capo_picker_options(): string {
    $html = '<option value="0">Sem capo</option>';
    for ($i = 1; $i <= 11; $i++) {
        $html .= "<option value=\"{$i}\">{$i}ª casa</option>";
    }
    return $html;
}

/**
 * Remove caracteres Unicode invisíveis que colam junto do texto (zero-width
 * space/joiner, BOM) — vêm de copiar de PDF/WhatsApp/Google Docs e, por não
 * aparecerem na tela, impedem silenciosamente o reconhecimento de "[Seção]"
 * ou de linha-só-de-acorde quando colam logo no início da linha.
 */
function chart_strip_invisible(string $text): string {
    return str_replace(["\xE2\x80\x8B", "\xE2\x80\x8C", "\xE2\x80\x8D", "\xEF\xBB\xBF"], '', $text);
}

function render_chord_sheet(string $text): string {
    [$stripped, $tags] = chart_extract_tags(chart_strip_invisible($text));
    // Sem nl2br() aqui — o CSS do .chord-sheet usa white-space:pre-wrap,
    // que já preserva as quebras de linha originais. Usar os dois juntos
    // duplicava as quebras (uma do <br>, outra do \n preservado).
    $escaped = htmlspecialchars($stripped);
    $rendered = preg_replace('/\[([^\[\]]+)\]/', '<span class="chord">$1</span>', $escaped);
    return chart_render_tags_back($rendered, $tags);
}

/**
 * Um "token" isolado parece acorde? (G, Bm7, Gadd9, Asus4, D/F#, E7(4/9), Abº/B…)
 * O grupo "(\([#b0-9\/]+\))?" cobre tensão adicionada entre parênteses
 * (E7(4/9), Bm7(b5), G7(9)); "º"/"°" cobre acorde diminuto (Bº, Abº/B) —
 * sem isso, um único token com esses caracteres quebrava a linha inteira
 * pra texto comum (não ficava em negrito). Precisa do modificador "u"
 * (unicode) pra classe de caracteres reconhecer "º"/"°" como um só ponto
 * de código, já que ocupam mais de 1 byte em UTF-8.
 */
function chord_token_looks_like_chord(string $token): bool {
    return (bool)preg_match('/^[A-G][#b]?[a-zA-Z0-9º°]*(\([#b0-9\/]+\))?(\/[A-G][#b]?)?$/u', $token);
}

/**
 * Nota isolada (não acorde pleno) — ex: um trecho de walking bass/riff onde
 * só se toca a nota, sem a harmonia do acorde junto. Convenção de digitação:
 * a nota entre parênteses, ex "(F#)". Pedido explícito do usuário: cifras
 * como a do Chart Builder às vezes marcam essas notas com um número grudado
 * (F#1, G1...) que não é acorde nenhum — isso vira "(F#)", "(G)" aqui.
 */
function chord_token_is_single_note(string $token): bool {
    return (bool)preg_match('/^\(([A-G][#b]?)\)$/', $token);
}

/**
 * Marcador de tag ({texto}) já extraída da linha — formato interno, nunca
 * aparece puro na tela (chart_extract_tags() troca pelo HTML de verdade
 * depois de decidir se a linha é "de acorde" ou texto comum). Usa \x01,
 * que não ocorre em texto digitado por gente, pra nunca colidir.
 */
function chart_tag_placeholder(int $i): string {
    return "\x01{$i}\x01";
}

/**
 * Tira toda "{texto}" da linha (tag pequena de destaque, colada onde a
 * pessoa escolher — ex: "G   {troca de tom aqui}"), guardando o conteúdo
 * à parte. Devolve [linha sem as tags (com um marcador no lugar), textos
 * das tags]. Precisa rodar ANTES de decidir se a linha é de acorde ou
 * texto comum, senão "{troca de tom aqui}" quebraria a detecção.
 */
function chart_extract_tags(string $line): array {
    $tags = [];
    $stripped = preg_replace_callback('/\{([^{}]+)\}/', function ($m) use (&$tags) {
        $tags[] = trim($m[1]);
        return chart_tag_placeholder(count($tags) - 1);
    }, $line);
    return [$stripped, $tags];
}

/** Troca os marcadores de volta pelo HTML da tag, já com o texto renderizado. */
function chart_render_tags_back(string $rendered, array $tags): string {
    return preg_replace_callback('/\x01(\d+)\x01/', function ($m) use ($tags) {
        return '<span class="chart-tag">' . htmlspecialchars($tags[(int)$m[1]]) . '</span>';
    }, $rendered);
}

/** A linha inteira é só acordes/notas isoladas (com espaço entre eles)? */
function is_chord_line(string $line): bool {
    $trimmed = trim($line);
    if ($trimmed === '') return false;
    foreach (preg_split('/\s+/', $trimmed) as $token) {
        if (preg_match('/^\x01\d+\x01$/', $token)) continue; // marcador de tag não atrapalha
        if (!chord_token_looks_like_chord($token) && !chord_token_is_single_note($token)) return false;
    }
    return true;
}

/**
 * Marca cada acorde da linha com <span class="chord">, preservando o
 * espaçamento original (alinha com a letra embaixo). Uma nota isolada
 * "(F#)" vira <span class="chord chord-note">F#</span> — os parênteses na
 * tela são só CSS (::before/::after), pra manter o texto do span
 * transponível igual a qualquer outro acorde.
 */
function render_chord_line(string $line): string {
    return preg_replace_callback('/\S+/', function ($m) {
        if (preg_match('/^\x01\d+\x01$/', $m[0])) return $m[0]; // marcador de tag, troca depois
        if (preg_match('/^\(([A-G][#b]?)\)$/', $m[0], $nm)) {
            return '<span class="chord chord-note">' . htmlspecialchars($nm[1]) . '</span>';
        }
        return '<span class="chord">' . htmlspecialchars($m[0]) . '</span>';
    }, $line);
}

function chart_normalize(string $s): string {
    $map = ['á'=>'a','à'=>'a','ã'=>'a','â'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c'];
    return strtr(mb_strtolower($s), $map);
}

/** Cor do badge por tipo de seção, por palavra-chave (aceita qualquer nome digitado; cai pro cinza se não reconhecer). */
function chart_section_color(string $title): string {
    $n = chart_normalize($title);
    if (str_contains($n, 'refrao') && str_contains($n, 'pre')) return 'badge-amber';
    if (str_contains($n, 'refrao'))      return 'badge-green';
    if (str_contains($n, 'verso'))       return 'badge-blue';
    if (str_contains($n, 'ponte'))       return 'badge-purple';
    if (str_contains($n, 'final'))       return 'badge-red';
    return 'badge-gray';
}

/**
 * Quebra o texto em seções: array de
 * ['title', 'repeat' => int, 'note' => string|null, 'body' => linhas cruas].
 * Cabeçalho aceita repetição opcional: "[Refrão]" ou "[Refrão (2x)]".
 * "nota:" pode aparecer mais de uma vez na mesma seção (vira várias linhas).
 */
function parse_chord_chart(string $text): array {
    $lines = preg_split('/\r\n|\r|\n/', chart_strip_invisible($text));
    $sections = [];
    $curIdx = -1;

    foreach ($lines as $line) {
        $trim = trim($line);

        if (preg_match('/^\[(.+?)(?:\s*\(\s*(\d+)\s*x\s*\))?\]$/i', $trim, $m)) {
            $sections[] = [
                'title'  => trim($m[1]),
                'repeat' => (isset($m[2]) && $m[2] !== '') ? (int)$m[2] : 1,
                'note'   => null,
                'body'   => [],
            ];
            $curIdx = count($sections) - 1;
            continue;
        }

        if ($curIdx === -1) continue; // texto solto antes de qualquer [Seção] — ignora

        if (preg_match('/^nota\s*:\s*(.+)$/i', $trim, $m)) {
            $noteLine = trim($m[1]);
            $sections[$curIdx]['note'] = $sections[$curIdx]['note'] === null
                ? $noteLine
                : $sections[$curIdx]['note'] . "\n" . $noteLine;
            continue;
        }

        $sections[$curIdx]['body'][] = $line; // mantém espaçamento original (alinha acorde/letra)
    }

    return $sections;
}

/**
 * Renderiza a cifra inteira. Detecta sozinho se tem estrutura de seção;
 * se não tiver nenhuma, cai pro formato simples (render_chord_sheet).
 * O "mapa" no topo é só a lista das seções na ordem em que foram
 * digitadas — sem precisar escrever isso separado.
 */
function render_chord_chart(string $text): string {
    $sections = parse_chord_chart($text);
    if (empty($sections)) {
        // Sem seção nenhuma: formato simples, continua funcionando igual antes.
        return '<div class="chord-sheet">' . render_chord_sheet($text) . '</div>';
    }

    $html = '<div class="chart-map">';
    foreach ($sections as $i => $sec) {
        $label = htmlspecialchars($sec['title']) . ($sec['repeat'] > 1 ? ' ×' . $sec['repeat'] : '');
        $html .= '<a href="#chart-sec-' . $i . '" class="badge ' . chart_section_color($sec['title']) . '" style="text-decoration:none">' . $label . '</a>';
    }
    $html .= '</div>';

    foreach ($sections as $i => $sec) {
        $html .= '<div id="chart-sec-' . $i . '" class="chart-section" style="scroll-margin-top:16px">';
        $html .= '<div class="chart-section-header">';
        $html .= '<span class="badge ' . chart_section_color($sec['title']) . '">' . htmlspecialchars($sec['title']);
        if ($sec['repeat'] > 1) $html .= ' ×' . $sec['repeat'];
        $html .= '</span>';
        if ($sec['note']) {
            $html .= '<span class="chart-note">' . nl2br(htmlspecialchars($sec['note'])) . '</span>';
        }
        $html .= '</div>';

        $bodyLines = [];
        foreach ($sec['body'] as $line) {
            [$stripped, $tags] = chart_extract_tags($line);
            $rendered = is_chord_line($stripped) ? render_chord_line($stripped) : htmlspecialchars($stripped);
            $bodyLines[] = $tags ? chart_render_tags_back($rendered, $tags) : $rendered;
        }
        $html .= '<div class="chord-sheet">' . implode("\n", $bodyLines) . '</div>';
        $html .= '</div>';
    }

    return $html;
}
