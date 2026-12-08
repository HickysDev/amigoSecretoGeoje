<?php
// Lista de desejos da eShop da Nintendo, a partir do texto copiado da página da lista (link de compartilhamento).
// Cada jogo vem assim:
//   * [Nome 19/11/26](https://www.nintendo.com/pt-br/store/products/slug/)
//   Current Price:R$ 110,49
//   ~~Regular Price:R$ 129,99~~
//   -15%
// Sem promoção só há "Regular Price"; jogo sem preço (ainda não lançado) não tem linha de preço.

const NINTENDO_ID_BASE = 5000000000;   // ids sintéticos, acima de qualquer appid da Steam

// Devolve os jogos no mesmo formato das listas da Steam (appid, nome, preco, centavos, ...).
function nintendo_ler(string $texto): array
{
    $jogos = [];
    $atual = null;
    $fechar = function () use (&$jogos, &$atual) {
        if ($atual !== null) {
            $jogos[$atual['appid']] = $atual;
        }
        $atual = null;
    };
    $anterior = '';
    foreach (preg_split('~\R~u', $texto) as $linha) {
        $linha = trim($linha);
        $anterior_linha = $anterior;
        if ($linha !== '') {
            $anterior = $linha;
        }
        if (preg_match('~^[*\-]\s*\[(.+)\]\((https?://(?:www\.)?nintendo\.com/[^)\s]+)\)$~u', $linha, $m)) {
            $fechar();
            $nome = trim(preg_replace('~\s*(?:\d{2}/\d{2}/\d{2}|Coming\s+\d{4}|Em breve.*)$~u', '', $m[1]));
            $slug = basename(rtrim(parse_url($m[2], PHP_URL_PATH) ?: '', '/'));
            if ($nome === '' || $slug === '') {
                continue;
            }
            $atual = [
                'appid'          => NINTENDO_ID_BASE + crc32($slug),
                'nome'           => mb_substr($nome, 0, 150),
                'ordem'          => count($jogos),
                'preco'          => 'Sem preço',
                'centavos'       => -1,
                'desconto'       => 0,
                'preco_original' => '',
                'promo_ate'      => 0,
                'url'            => 'https://www.nintendo.com/pt-br/store/products/' . $slug . '/',
                'capa'           => '',
                'loja'           => 'nintendo',
            ];
        } elseif (
            // Texto copiado direto da página (sem links): o nome vem numa linha e a data na seguinte.
            preg_match('~^(?:\d{2}/\d{2}/\d{2}|Coming\s+\d{4}|Em breve.*)$~u', $linha)
            && $anterior_linha !== ''
            && !preg_match('~^(?:Current Price|Regular Price|-\d{1,3}%|Saiba mais)~u', $anterior_linha)
        ) {
            $fechar();
            $nome = mb_substr($anterior_linha, 0, 150);
            $slug = trim(preg_replace('~[^a-z0-9]+~', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nome) ?: $nome)), '-');
            $atual = [
                'appid'          => NINTENDO_ID_BASE + crc32($slug !== '' ? $slug : $nome),
                'nome'           => $nome,
                'ordem'          => count($jogos),
                'preco'          => 'Sem preço',
                'centavos'       => -1,
                'desconto'       => 0,
                'preco_original' => '',
                'promo_ate'      => 0,
                'url'            => 'https://www.nintendo.com/pt-br/search/?q=' . rawurlencode($nome),
                'capa'           => '',
                'loja'           => 'nintendo',
            ];
        } elseif ($atual !== null) {
            if (preg_match('~Current Price:\s*(R\$\s*[\d.,]+)~u', $linha, $m)) {
                $atual['preco'] = preg_replace('~\s+~u', ' ', $m[1]);
                $atual['centavos'] = valor_centavos($m[1]) ?? -1;
                $atual['_atual'] = true;
            } elseif (preg_match('~Regular Price:\s*(R\$\s*[\d.,]+)~u', $linha, $m)) {
                if (!empty($atual['_atual'])) {
                    $atual['preco_original'] = preg_replace('~\s+~u', ' ', $m[1]);
                } else {
                    $atual['preco'] = preg_replace('~\s+~u', ' ', $m[1]);
                    $atual['centavos'] = valor_centavos($m[1]) ?? -1;
                }
            } elseif (preg_match('~^-(\d{1,3})%$~', $linha, $m)) {
                $atual['desconto'] = (int) $m[1];
            }
        }
    }
    $fechar();
    foreach ($jogos as &$j) {
        unset($j['_atual']);
        if ($j['preco_original'] === '') {
            $j['desconto'] = 0;
        }
    }
    unset($j);
    return array_slice(array_values($jogos), 0, 500);
}

// Lista de desejos publicada em um site do Grok App Builder (*.grok.me), como o do Rocha: os jogos
// vêm no HTML, um <article> por jogo (capa, nome, preço da eShop, desconto e "Oferta até <data>").
// Só aceita https em *.grok.me e não segue redirecionamentos (qualquer pessoa cria um subdomínio).
function nintendo_site_valido(string $url): bool
{
    $p = parse_url($url);
    return is_array($p) && ($p['scheme'] ?? '') === 'https'
        && preg_match('~^[a-z0-9-]+(?:\.[a-z0-9-]+)*\.grok\.me$~i', $p['host'] ?? '') === 1
        && !isset($p['port']) && !isset($p['user']);
}

function nintendo_ler_site(string $url): ?array
{
    if (!nintendo_site_valido($url) || !function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_MAXFILESIZE    => 3000000,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 AmigoSecreto/1.0',
    ]);
    $html = curl_exec($ch);
    if ($html === false || curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200 || strlen($html) > 3000000) {
        return null;
    }
    $meses = ['jan' => 1, 'fev' => 2, 'mar' => 3, 'abr' => 4, 'mai' => 5, 'jun' => 6,
              'jul' => 7, 'ago' => 8, 'set' => 9, 'out' => 10, 'nov' => 11, 'dez' => 12];
    $texto = fn(string $s): string => trim(html_entity_decode(strip_tags(preg_replace('~<!--.*?-->~s', '', $s)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $jogos = [];
    preg_match_all('~<article\b.*?</article>~s', $html, $artigos);
    foreach ($artigos[0] as $a) {
        if (!preg_match('~<h3[^>]*>(.*?)</h3>~s', $a, $m) || ($nome = $texto($m[1])) === '') {
            continue;
        }
        $slug = trim(preg_replace('~[^a-z0-9]+~', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nome) ?: $nome)), '-');
        $capa = '';
        if (preg_match('~<img[^>]+src="(https://assets\.nintendo\.com/[^"]+)"~', $a, $m)) {
            $capa = str_replace('w_320', 'w_640', html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5));
        }
        preg_match_all('~R\$\s*[\d.,]+~u', $texto($a), $precos);
        $preco = $precos[0][0] ?? '';
        $original = $precos[0][1] ?? '';
        $promo_ate = 0;
        if ($original !== '' && preg_match('~Oferta até\s*(\d{1,2}) de ([a-zç]{3})\S*\s+de (\d{4})~iu', $texto($a), $m) && isset($meses[strtolower($m[2])])) {
            $promo_ate = mktime(23, 59, 59, $meses[strtolower($m[2])], (int) $m[1], (int) $m[3]);
        }
        $jogos[] = [
            'appid'          => NINTENDO_ID_BASE + crc32($slug !== '' ? $slug : $nome),
            'nome'           => mb_substr($nome, 0, 150),
            'ordem'          => count($jogos),
            'preco'          => $preco !== '' ? preg_replace('~\s+~u', ' ', $preco) : 'Sem preço',
            'centavos'       => $preco !== '' ? (valor_centavos($preco) ?? -1) : -1,
            'desconto'       => $original !== '' && preg_match('~−\s*(\d{1,3})\s*%~u', $texto($a), $m) ? (int) $m[1] : 0,
            'preco_original' => preg_replace('~\s+~u', ' ', $original),
            'promo_ate'      => $promo_ate,
            'url'            => 'https://www.nintendo.com/pt-br/search/?q=' . rawurlencode($nome),
            'capa'           => $capa,
            'loja'           => 'nintendo',
        ];
    }
    return array_slice($jogos, 0, 500);
}
// Lê o site e completa as capas que faltam pelo IGDB. null se o site não respondeu ou não tem jogos.
function nintendo_importar_site(string $url): ?array
{
    $jogos = nintendo_ler_site($url);
    if (!$jogos) {
        return null;
    }
    $sem_capa = array_column(array_filter($jogos, fn($jg) => $jg['capa'] === ''), 'nome');
    $capas = $sem_capa ? capas_buscar($sem_capa) : [];
    foreach ($jogos as &$jg) {
        $jg['capa'] = $jg['capa'] ?: ($capas[$jg['nome']] ?? '');
    }
    return $jogos;
}
