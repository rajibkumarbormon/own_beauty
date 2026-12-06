# Own Beauty BD — product texts, part 2:
#  1. cleans research notes out of the long descriptions (data/pdesc): "by the listing", "This list is from <shop> (checked …)",
#     "Not specified in the provided description", so customers see only facts about the product;
#  2. writes a short description (d) for every product from its own long description — what it does, key ingredients,
#     who it suits — instead of the same sentence pattern on every product (better for Google: no near-copies).
#   python3 seed/unique-desc.py            (run from the project folder; only changes files whose text changes)
import json, glob, re, html, os
import sys; sys.exit('unique-desc.py is replaced by seed/own-words.py (it would undo the new texts). Run: python3 seed/own-words.py')

def txt(h): return re.sub(r'\s+', ' ', html.unescape(re.sub(r'<[^>]+>', ' ', h or ''))).strip()
def cut(t, n): return t if len(t) <= n else t[:n - 1].rsplit(' ', 1)[0].rstrip(',;:') + '…'
def sent(t, n=230):
    """first sentence(s) of t, at most n characters, ending with a full stop"""
    t = t.strip()
    parts = re.split(r'(?<=[.!?])\s+(?=[A-Z0-9])', t); o = ''
    for p in parts:
        if len(o) + len(p) + 1 > n: break
        o = (o + ' ' + p).strip()
    if not o: o = cut(t, n).rstrip('…').rstrip(',;: ') + '.'
    return o if o[-1] in '.!?' else o + '.'

NOTE = [
    (r',?\s*by the (?:retail )?listings?\b', ''),
    (r",?\s*by the (?:brand|distributor)['’]s (?:descriptions?|statements?|listings?|figures?)", ''),
    (r'This list is (?:copied )?from [^<]{0,200}?\(checked [^)]{0,40}\)\.?\s*', ''),
    (r'It matches, item for item[^<]{0,300}?names\.\s*', ''),
    (r'The country of origin is from [^<.]{0,80}\.\s*', ''),
    (r'Dodoskin gives [^<]{0,200}?\.\s*', ''),
    (r'(?:Full ingredient list |Country of origin )?[Nn]ot specified in the provided (?:description|text)[^<]{0,140}?(?:\.|(?=<))\s*', ''),
    (r'the listing suggests (\w+ing)', r'try \1'),
    (r'the listing suggests', 'we suggest'),
    (r',?\s*(?:as )?the listing (?:says|advises)', ''),
    (r'\s*It matches [^<]{0,120}?\.(?=\s|<|$)', ''),
    (r'\s*This list matches [^<]{0,200}?\(checked [^)]{0,40}\)\.', ''),
    (r',?\s*which matches the list [^<]{0,80}?\(checked [^)]{0,40}\)', ''),
    (r'\s*Ingredient list compiled from [^<]{0,120}?\.(?=\s|<|$)', ''),
    (r',?\s*as listed by product retailers', ''),
    (r'Ingredient list reported by a product retailer:\s*', ''),
    (r'\s*\(checked [^)]{0,40}\)', ''),
    (r"\s*Dodoskin\b[^<]{0,200}?\.(?=\s|<|$)", ''),
    (r'Directions follow [^,<]{1,40}, a [^,<]{0,40}retailer, as\s*', ''),
    (r'\s*The directions are from [^.<]{0,60}retailer\.', ''),
    (r"\s*Dodoskin(?:'s| lists| gives| adds)[^<]{0,200}?\.(?=\s|<|$)", ''),
    (r'This list is from[^<]{0,200}$', ''),
    (r",?\s*(?:by the retailer's description|as the listing suggests)", ''),
    (r'\s*or the retailer[’\']s listing', ''),
    (r"(?:(?<=[.!?•]\s)|(?<=>)|(?<=^))[^.<!?•,]{0,200}?(?:Dodoskin|retailer|\(checked [^)]{0,40}\)|cut off in copying|the listing)[^<]{0,250}?(?:\.(?=\s|<|$)|$)\s*", ''),
]
SHOP = re.compile(r'before publication|should not be substituted|could not be reliably verified|Dodoskin|YesStyle|Vitacost|Lookfantastic|Well\.ca|Olive Young|Jolse|INCIDecoder|Arogga|Lyko|Stylevana|Sephora|Amazon|Daraz')
def drop_shops(t):
    """remove each sentence that names another shop; an ingredient list run into such a note keeps the list"""
    if not SHOP.search(t): return t
    out = []
    for sn in re.split(r'(?<=[.!?])\s+(?=[A-Z•])', t):
        if not SHOP.search(sn): out.append(sn); continue
        m = list(re.finditer(r'\s(?=(?:The|We|Ingredient|According|This|It|YesStyle|Vitacost|Well\.ca|Lookfantastic|Dodoskin)\b)', sn[:SHOP.search(sn).start() + 1]))
        if sn.count(',') > 3 and m: out.append(sn[:m[-1].start()].rstrip())
    return ' '.join(x for x in out if x)
def clean(h):
    for a, b in NOTE: h = re.sub(a, b, h)
    h = re.sub(r'(?<=>)([^<]+)', lambda m: drop_shops(m.group(1)), h) if '<' in h else drop_shops(h)
    for _ in range(3):
        h = re.sub(r'<(li|p|strong|b|em|i)>\s*</\1>\s*', '', h)
        h = re.sub(r'<(ul|ol)>\s*</\1>\s*', '', h)
        h = re.sub(r'<h([2-5])>[^<]*</h\1>\s*(?=<h[2-5]>|$)', '', h)   # a heading left with nothing under it
    return re.sub(r'\s+(?=[.,])', '', h).strip()

def sections(h):
    """{heading: html under it}, '' = text before the first heading"""
    out = {}; parts = re.split(r'<h[2-5][^>]*>(.*?)</h[2-5]>', h, flags=re.S)
    out[''] = parts[0]
    for i in range(1, len(parts) - 1, 2): out.setdefault(txt(parts[i]).lower(), parts[i + 1])
    return out
def items(body):
    o = []
    for li in re.findall(r'<li>(.*?)</li>', body, re.S):
        t = txt(re.sub(r'^\s*(?:<p>)?\s*<(strong|b)>[^<]{0,80}</\1>\s*:?\s*', '', li)).lstrip(':–- ').strip()
        if len(t) > 8: o.append(t[0].upper() + t[1:])
    return o
def paras(body): return [txt(p) for p in re.findall(r'<p>(.*?)</p>', body, re.S) if len(txt(p)) > 40]

def lead(S):
    for k in ('', 'full description', 'description', 'overview'):
        if k in S:
            p = paras(S[k])
            if p: return sent(p[0], 260)
    for k in S:
        if k.startswith('how it works') or k == 'benefits' or k.startswith('concerns solved'):
            it = items(S[k])
            if it:
                o = ''
                for x in it[:3]:
                    s = sent(x, 140)
                    if len(o) + len(s) > 260: break
                    o = (o + ' ' + s).strip()
                if o: return o
            p = paras(S[k])
            if p: return sent(p[0], 260)
    return ''
def suits(S):
    for k in ('who it suits', 'skin type', 'skin & lip type'):
        if k in S:
            t = items(S[k]) or paras(S[k]) or [txt(S[k])]
            t = t[0] if t else ''
            if 5 < len(t) < 160:
                t = t.rstrip('.')
                return 'Suits ' + t[0].lower() + t[1:] + '.' if not re.match(r'(?i)suits|good for|best for|made for|ideal', t) else t + '.'
    return ''
def made(S, old):
    t = txt(S.get('made in', ''))
    t = re.sub(r'(?i)^made in\s+', '', t)
    if 2 < len(t) < 40 and not re.search(r'(?i)not |check|unknown', t): return 'Made in ' + t.rstrip('.') + '.'
    m = re.search(r'Made in [A-Z][A-Za-z ]{2,25}\.', old or ''); return m.group(0) if m else ''

def keyings(D, S):
    """the few key ingredients: from the ing field when it is a short "Key ingredients:" line, else the Key ingredients section"""
    ing = txt(D.get('ing', ''))
    if ing.lower().startswith('key ingredients') and len(ing) < 200: t = ing.split(':', 1)[1]
    elif 'key ingredients' in S:
        it = items(S['key ingredients']); t = ', '.join(re.split(r'[:(–-]', x)[0] for x in it) if it else txt(S['key ingredients'])
        if len(t) > 220: return []
    else: return []
    return [x.strip(' .') for x in t.split(',') if 1 < len(x.strip(' .')) < 50]

P = {f: json.load(open(f, encoding='utf-8')) for f in glob.glob('data/products/*.json')}
byk = {}
for f, p in P.items(): byk.setdefault(p.get('dk'), []).append(f)
nc = nd = nk = 0
for f in sorted(glob.glob('data/pdesc/*.json')):
    k = os.path.basename(f)[:-5]; D = json.load(open(f, encoding='utf-8')); D0 = json.dumps(D, ensure_ascii=False)
    for fld in ('h', 'use', 'ing'):
        if isinstance(D.get(fld), str): D[fld] = clean(D[fld])
    if len(txt(json.loads(D0).get('ing', ''))) > 2 and len(txt(D.get('ing', ''))) < 3: D['ing'] = 'Please check the full ingredient list on the pack.'
    if D0 != json.dumps(D, ensure_ascii=False): nc += 1
    S = sections(D.get('h', ''))
    L = lead(S); old = D.get('d', '')
    if not L and not old.endswith('100% original from Own Beauty BD, with cash on delivery all over Bangladesh.'):   # no benefits text: keep the short facts we had (type, concern) and add the product's own ingredients and directions
        L = ' '.join(x for x in re.split(r'(?<=\.)\s+', old) if not re.match(r'(?:100% original|Get the original|Made in)', x))
    if old.endswith('100% original from Own Beauty BD, with cash on delivery all over Bangladesh.'): L = ''   # written by this script already: run again safely
    if L and len(L) > 40:
        names = [x for x in keyings(D, S) if x.lower() not in L.lower()][:4]
        ing = ('Key ingredients: ' + ', '.join(names) + '.') if names else ''
        first = re.match(r'[^.]{20,200}?\.(?=\s|$)', old or '')
        if len(L) < 120 and first and first.group(0) not in L: L = first.group(0) + ' ' + L
        new = ' '.join(x for x in (L, ing, suits(S), made(S, old), '100% original from Own Beauty BD, with cash on delivery all over Bangladesh.') if x)
        new = re.sub(r'\s+([.,])', r'\1', re.sub(r'\s+', ' ', new)).strip()
        new = re.sub(r'\.{2,}', '.', new)
        if new != old: D['d'] = new; nd += 1
        for pf in byk.get(k, []):
            p = P[pf]; sd = cut(new, 150)
            if p.get('d') != sd: p['d'] = sd; json.dump(p, open(pf, 'w', encoding='utf-8'), ensure_ascii=False, separators=(',', ':')); nk += 1
    if D0 != json.dumps(D, ensure_ascii=False): json.dump(D, open(f, 'w', encoding='utf-8'), ensure_ascii=False, separators=(',', ':'))
# where it is made, kept as its own field (mk), since the short text is cut to 150 letters; the K-Beauty / Japanese collections use it
# only real country names, written one way (the long texts sometimes say "Korea", "United States" or "Not specified")
COUNTRY = {k.lower(): v for v, ks in {
    'South Korea': ['South Korea', 'Korea', 'South Kore', 'Republic of Korea'], 'USA': ['USA', 'United States', 'USA Variant', 'US', 'United States of America'],
    'Japan': ['Japan'], 'India': ['India'], 'France': ['France', 'Franc'], 'Canada': ['Canada'], 'China': ['China'], 'Thailand': ['Thailand'], 'Indonesia': ['Indonesia'],
    'Spain': ['Spain'], 'Germany': ['Germany'], 'Poland': ['Poland'], 'UK': ['United Kingdom', 'UK', 'England'], 'Switzerland': ['Switzerland'], 'Jamaica': ['Jamaica'],
    'Chile': ['Chile'], 'Mexico': ['Mexico'], 'Egypt': ['Egypt'], 'Bangladesh': ['Bangladesh'], 'Italy': ['Italy'], 'Taiwan': ['Taiwan'], 'Malaysia': ['Malaysia'],
    'Vietnam': ['Vietnam'], 'Turkey': ['Turkey'], 'Australia': ['Australia'], 'Belgium': ['Belgium'], 'Netherlands': ['Netherlands'], 'Pakistan': ['Pakistan']}.items() for k in ks}
nm = 0
for pf, p in P.items():
    try: D = json.load(open('data/pdesc/' + str(p.get('dk')) + '.json', encoding='utf-8'))
    except Exception: continue
    m = re.search(r'Made in ([A-Z][A-Za-z ]+?)\.', D.get('d', '') or '')
    mk = COUNTRY.get(re.sub(r'(?i)^made in\s+', '', m.group(1)).strip().lower(), '') if m else ''
    if mk != p.get('mk', ''):
        if mk: p['mk'] = mk
        else: p.pop('mk', None)
        json.dump(p, open(pf, 'w', encoding='utf-8'), ensure_ascii=False, separators=(',', ':')); nm += 1
print('made in', nm)
print('cleaned', nc, 'new short descriptions', nd, 'products updated', nk)
