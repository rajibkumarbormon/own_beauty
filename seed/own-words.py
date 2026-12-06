# Own Beauty BD — writes every product's description, details and how-to-use in our own words.
# Facts (key ingredients, skin types, claims, amounts, full INCI list, origin) are read once from
# the old texts and kept in seed/own-facts.json; the words come from seed/own_words_kb.py.
# Safe to run again: it rebuilds from the saved facts. Run from the repository root:
#   python3 seed/own-words.py
import json, os, re, glob, hashlib, html, sys, subprocess
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from hand_written import H as HAND
from own_words_kb import ING, T, FLAGS, FLAG_TXT, SKIN, SKIN_TXT, SKIN_SHORT, HAIR, HAIR_TXT, CONCERN_TXT

PD, PR, FACTS = 'data/pdesc', 'data/products', 'seed/own-facts.json'
SRC = '466c7c23'   # last commit with the original (copied) texts, read only for facts
PROMISE = '<h3>Why buy from Own Beauty BD</h3><ul><li>100% original, from the brand or authorised importers</li><li>Cash on delivery all over Bangladesh</li><li>Return within 3 days if it arrives damaged, leaking or wrong</li><li>Help on WhatsApp before and after you buy</li></ul>'
TAIL = '100% original from Own Beauty BD, with cash on delivery all over Bangladesh.'
SUBS = {c: [(x['s'], re.compile(x['re'], re.I)) for x in L] for c, L in json.load(open('subcats.json')).items() if c[0] != '_'}

def plain(h): return re.sub(r'\s+', ' ', html.unescape(re.sub(r'<[^>]+>', ' ', h or ''))).strip()
def e(s): return html.escape(s, quote=False)
def sections(h):
    out = {}; cur = '_intro'
    for part in re.split(r'(<h[3-5]>.*?</h[3-5]>)', h or ''):
        m = re.match(r'<h[3-5]>(.*?)</h[3-5]>', part)
        if m: cur = plain(m.group(1)).lower()
        else: out[cur] = out.get(cur, '') + part
    return out
def sub_of(p):
    if p.get('sub'): return p['sub']
    n = (p.get('n') or '').lower(); b = (p.get('b') or '').lower()
    if b and n.startswith(b): n = n[len(b):]
    for s, r in SUBS.get(p.get('c', ''), []):
        if r.search(n): return s
    return ''

def facts_from(p, q):
    sec = sections(q.get('h', ''))
    ing = q.get('ing') or p.get('ing') or ''
    inci = ''
    for k, v in sec.items():
        if re.search(r'^(full )?ingredients?( list)?$|full ingredient|full material', k): inci = plain(v)
    if not inci and not ing.startswith('Key ingredients') and ing.count(',') >= 5: inci = ing
    inci = re.sub(r'^(full )?ingredients?( list)?:\s*', '', inci, flags=re.I).strip()
    keytxt = ' '.join(plain(v) for k, v in sec.items() if re.search(r'key ingredient|active|benefit|works|_intro', k)) + ' ' + (ing if ing.startswith('Key ingredients') else '') + ' ' + re.sub(r'Key ingredients:.*', '', q.get('d') or '')
    alltxt = plain(q.get('h', '')).replace(inci, ' ') + ' ' + (q.get('d') or '') + ' ' + (p.get('d') or '') + ' ' + (q.get('use') or '')
    suits = ' '.join(plain(v) for k, v in sec.items() if re.search(r'suit|who|skin type', k)) + ' ' + (q.get('d') or '')
    use = q.get('use') or p.get('use') or plain(sec.get('how to use', ''))
    name = p.get('n', '')
    top = ', '.join(inci.split(',')[:12])
    act = []
    for key, rx, *_ in ING:
        s = 3 if re.search(rx, name, re.I) else 2 if re.search(rx, keytxt, re.I) else 1 if re.search(rx, top, re.I) else 0
        if key == 'glycerin' and s < 2: s = 0
        if s: act.append((key, s))
    act.sort(key=lambda x: -x[1])
    low = alltxt.lower()
    f = {'inci': inci, 'act': [k for k, _ in act[:5]], 'prim': [k for k, s in act[:5] if s >= 2],
         'flags': [k for k, rx in FLAGS if re.search(rx, low)],
         'skin': [k for k, rx in SKIN if re.search(rx, suits.lower())] or [k for k, rx in SKIN if re.search(rx, low)][:3],
         'hair': [k for k, rx in HAIR if re.search(rx, low)] if p.get('c') == 'Hair care' else []}
    u = use.lower()
    m = re.search(r'\b((?:\d+\s*(?:-|–|to)\s*\d+|\d+|a few|one|two|three)\s+(?:drops?|pumps?|sprays?|pushes?)|pump\s+(?:\d+\s*(?:-|–|to)\s*\d+|\d+|once|twice)\s*times?|(?:a\s+)?(?:pea|coin|almond|grain of rice|cherry)[- ]sized?(?: amount)?)\b', u)
    if m: f['amt'] = re.sub(r'\s+', ' ', m.group(1).replace('–', ' to ').replace('-', ' to ')).replace('pea to sized', 'pea-sized').replace('coin to sized', 'coin-sized').strip()
    m = re.search(r'\b(once|twice|\d\s*(?:-|–|~|to)\s*\d|one to two|two to three|three to four)\s*(?:times?\s*)?(?:a|per|each)\s*(day|week)\b', u)
    if m: f['freq'] = (re.sub(r'\s*(?:-|–|~|to)\s*', ' to ', m.group(1)) + ('' if m.group(1) in ('once', 'twice') else ' times') + ' a ' + m.group(2))
    elif re.search(r'morning and (?:night|evening)|daily|every day|day and night', u): f['freq'] = 'daily'
    am, pm = re.search(r'\bmorning|\bam\b|daytime', u), re.search(r'night|evening|bedtime|\bpm\b', u)
    if f.get('freq') in ('daily', 'twice a day'): am = pm = None
    if am and not pm: f['time'] = 'am'
    elif pm and not am: f['time'] = 'pm'
    m = re.search(r'(\d+\s*(?:-|–|~|to)\s*\d+|\d+)\s*(?:minutes|mins?)\b', u)
    if m: f['min'] = re.sub(r'\s*(?:-|–|~|to)\s*', ' to ', m.group(1))
    m = re.search(r'spf\s*(\d{2}\+?)', name.lower() + ' ' + low)
    if m: f['spf'] = m.group(1)
    m = re.search(r'\bpa\s?(\+{2,4})', name.lower() + ' ' + low)
    if m: f['pa'] = m.group(1)
    m = re.search(r'(\d+)\s*\+?\s*(months?|years?)\s*(?:\+|and (?:up|above|older)|old|onwards|or older)', low)
    if m and p.get('c') == 'Baby care': f['age'] = m.group(1) + ' ' + m.group(2)
    return f

def an(w): return 'an' if w[:1].lower() in 'aeio' or w.lower().startswith(('uv', 'ultra')) else 'a'
def lst(x): return x[0] if len(x) == 1 else ', '.join(x[:-1]) + ' and ' + x[-1]
ADJ = ['fragrance-free', 'alcohol-free', 'paraben-free', 'sulfate-free', 'silicone-free', 'vegan', 'cruelty-free', 'hypoallergenic', 'non-comedogenic', 'lightweight', 'non-greasy', 'waterproof', 'long-lasting', 'BPA-free', 'tear-free']
IK = {k: (n, s, l) for k, _, n, s, l in ING}

def write(p, f, name, pid, shared=False):
    h = int(hashlib.md5(pid.encode()).hexdigest(), 16)
    sub = sub_of(p); t = T.get(sub) or T.get('_' + p.get('c', '')) or T['_Skincare']
    what, role, steps, amt0, tips = t
    b = p.get('b', ''); mk = p.get('mk', '')
    by = '' if not b or name.lower().startswith(b.lower()[:4]) else f' by {b}'
    s1 = [f'{name}{by} is {an(what)} {what}.', f'Meet {name}{by}, {an(what)} {what}.', f'{name}{by} is {an(what)} {what}, easy to add to your daily routine.', f'Looking for {an(what)} {what}? {name}{by} is a reliable pick.'][h % 4]
    out = [s1]
    if mk: out.append([f'It is made in {mk}.', f'This one comes from {mk}.', f'Origin: {mk}.'][h // 4 % 3])
    prim = [k for k in f['prim'] if k in IK]; sec = [k for k in f['act'] if k in IK and k not in prim]
    if len(prim) >= 2: out.append(f'{IK[prim[0]][0]} {IK[prim[0]][1]}, while {IK[prim[1]][0][0].lower() + IK[prim[1]][0][1:] if prim[1] not in ("vitc","vite","vitb12","pdrn","pha","aha") else IK[prim[1]][0]} {IK[prim[1]][1]}.')
    elif prim: out.append(f'The star ingredient is {IK[prim[0]][0].lower() if prim[0] not in ("vitc","vite","vitb12","pdrn","pha","aha") else IK[prim[0]][0]}, which {IK[prim[0]][1]}.' if not IK[prim[0]][0].endswith('s') else f'Its key ingredients are {IK[prim[0]][0].lower()}, which {IK[prim[0]][1]}.')
    rest = [IK[k][0] for k in (prim[2:] + sec)][:3]
    if rest: out.append(f'The formula also includes {lst(rest)}.')
    if f.get('spf'): out.append(f'It gives SPF {f["spf"]}{" PA" + f["pa"] if f.get("pa") else ""} protection against UVA and UVB.')
    skc = p.get('c') in ('Skincare', 'Sunscreen', 'Body care', 'Combo')
    who = [SKIN_SHORT[k] for k in f['skin'] if k != 'all skin types' and (skc or k in ('oily', 'dry', 'sensitive', 'combination'))][:3] if skc or p.get('c') == 'Makeup' else []
    if 'all skin types' in f['skin'] and not who: out.append('It is suitable for all skin types.')
    elif who: out.append(f'It works well for {lst(who)}.')
    hw = [HAIR_TXT[k].lower() for k in f['hair']][:3]
    if hw: out.append(f'It is a good match for {lst(hw)}.')
    if p.get('k') in CONCERN_TXT and p.get('c') in ('Skincare', 'Sunscreen', 'Hair care', 'Body care', 'Combo'): out.append([f'Choose it if {CONCERN_TXT[p["k"]]} is your main concern.', f'A good pick for anyone working on {CONCERN_TXT[p["k"]]}.'][h % 2])
    adj = [a for a in ADJ if a.lower() in f['flags']][:3]
    if adj: out.append(f'The formula is {lst(adj)}.')
    if shared: pass
    elif p.get('vlabel') and p.get('vtype') == 'color': out.append(f'This listing is for the shade {p["vlabel"]}.')
    elif p.get('vlabel'): out.append(f'This listing is for the {p["vlabel"]} size.')
    if f.get('age'): out.append(f'Suitable from {f["age"]}.')
    out.append(role)
    intro = ' '.join(out)
    hd = HAND.get(pid)
    if hd: intro = hd['intro']
    # how to use
    amt = f.get('amt') or amt0
    f = dict(f, inci=re.sub(r'\s*(?:Total ingredient|Please note|Note:|Ingredient lists?|Ingredients? (?:may|can|are)|Always check|\*).*$', '', f['inci'], flags=re.I).rstrip(' ,;'))
    m = re.match(r'pump (.+?)\s*times?$', amt)
    if m: amt = {'once': 'one pump', 'twice': 'two pumps'}.get(m.group(1), m.group(1) + ' pumps')
    st = list(hd['use']) if hd else [s.replace('{amt}', amt) for s in steps]
    st = [s if s.strip() else s for s in st if s.strip() and '{amt}' not in s]
    if hd: pass
    elif f.get('min') and not any('minute' in s for s in st): st.insert(max(1, len(st) - 1), f'Leave it on for about {f["min"]} minutes.')
    if f.get('freq') and not hd and not any(f['freq'] in s for s in st): st.append(f'Use it {f["freq"]}.' if f['freq'] != 'daily' else 'Use it every day for the best results.')
    if f.get('time') == 'am' and not hd: st.append('It works best in your morning routine.')
    if f.get('time') == 'pm' and not hd: st.append('It works best in your night routine.')
    tp = list(tips)
    if any(k in f['act'] for k in ('retinol', 'glycolic', 'lactic', 'mandelic', 'aha', 'salicylic', 'vitc', 'tranexamic')) and not any('sunscreen' in x.lower() for x in tp):
        tp.append('Wear sunscreen every morning while you use this product.')
    if p.get('c') in ('Skincare', 'Sunscreen', 'Body care', 'Hair care') and not any('patch' in x.lower() for x in tp): tp.append('Patch test on your inner arm 24 hours before first use.')
    # details page
    H = ''   # the intro (d) is shown above these details on the page
    ks = (prim + sec)[:5]
    if hd and 'keys' in hd: ks = hd['keys']
    if ks: H += '<h3>Key ingredients</h3><ul>' + ''.join(f'<li><b>{e(IK[k][0])}</b>: {e(IK[k][2])}</li>' for k in ks) + '</ul>'
    if hd: H += '<h3>Why we like it</h3><ul>' + ''.join(f'<li>{e(x)}</li>' for x in hd['why']) + '</ul>'
    good = [SKIN_TXT[k] for k in f['skin'] if skc or k in ('oily', 'dry', 'sensitive', 'combination', 'all skin types')][:4] + [HAIR_TXT[k] for k in f['hair']][:4]
    if p.get('k') in CONCERN_TXT and p.get('c') in ('Skincare', 'Sunscreen', 'Hair care', 'Body care', 'Combo'): good.append('Anyone working on ' + CONCERN_TXT[p['k']])
    if hd: good = hd['who']
    if good: H += '<h3>Who it is for</h3><ul>' + ''.join(f'<li>{e(g)}</li>' for g in good) + '</ul>'
    hi = [FLAG_TXT[k] for k in f['flags'] if k in FLAG_TXT][:6]
    if f.get('spf'): hi.insert(0, f'SPF {f["spf"]}{" PA" + f["pa"] if f.get("pa") else ""} broad-spectrum protection')
    size = (re.search(r'(\d+(?:\.\d+)?\s?(?:ml|g|gm|kg|l|oz|pcs|pieces|sheets?|patches|pads|ea|capsules|tablets)\b)', name, re.I) or [None, ''])[1]
    if size: hi.append(f'Pack size: {size}')
    if hi: H += '<h3>Highlights</h3><ul>' + ''.join(f'<li>{e(x)}</li>' for x in hi) + '</ul>'
    H += '<h3>How to use</h3><ol>' + ''.join(f'<li>{e(s)}</li>' for s in st) + '</ol>'
    H += '<h3>Tips from Own Beauty BD</h3><ul>' + ''.join(f'<li>{e(x)}</li>' for x in tp) + '</ul>'
    if f['inci']: H += f'<h3>Full ingredient list</h3><p>{e(f["inci"])}</p>'
    if mk: H += f'<h3>Made in</h3><p>{e(mk)}</p>'
    H += PROMISE
    names = [IK[k][0] for k in ks]
    ing = ('Key ingredients: ' + ', '.join(names) + '.' if names else '') + ((' Full ingredient list: ' if names else '') + f['inci'] if f['inci'] else '')
    return intro, H, ' '.join(st), ing.strip()

def cut(s, n):
    if len(s) <= n: return s
    return s[:n].rsplit(' ', 1)[0].rstrip(',;:') + '…'

facts = json.load(open(FACTS)) if os.path.exists(FACTS) else {}
prods = {os.path.basename(x)[:-5]: json.load(open(x)) for x in glob.glob(PR + '/*.json')}
by_dk = {}
for pid, p in sorted(prods.items()): by_dk.setdefault(p.get('dk') or pid, []).append(pid)
nd = np_ = 0
for dk, ids in sorted(by_dk.items()):
    qf = f'{PD}/{dk}.json'; q = json.load(open(qf)) if os.path.exists(qf) else {}
    base = prods[ids[0]]
    if dk not in facts:   # facts come from the original texts (before our rewrite), kept in git
        try: q0 = json.loads(subprocess.run(['git', 'show', f'{SRC}:{qf}'], capture_output=True, text=True, check=True).stdout)
        except Exception: q0 = q
        facts[dk] = facts_from(base, q0)
    f = facts[dk]
    name = base.get('n', '')
    if len(ids) > 1: name = re.sub(r'\s*\([^()]*\)\s*$', '', name).strip() or name
    intro, H, use, ing = write(base, f, name, dk, len(ids) > 1)
    nq = {'h': H, 'd': intro + ' ' + TAIL, 'use': use, 'own': 2}
    if ing: nq['ing'] = ing
    if nq != q: json.dump(nq, open(qf, 'w', encoding='utf-8'), ensure_ascii=False, separators=(',', ':')); nd += 1
    for pid in ids:
        p = prods[pid]; old = dict(p)
        nm = p.get('n', '')
        pi = write(p, f, nm, dk)[0] if len(ids) > 1 else intro
        p['d'] = cut(pi, 150)
        if 'use' in p: p['use'] = use
        if 'ing' in p:
            if ing: p['ing'] = ing
            else: p.pop('ing')
        if p != old: json.dump(p, open(f'{PR}/{pid}.json', 'w', encoding='utf-8'), ensure_ascii=False, separators=(',', ':')); np_ += 1
json.dump(facts, open(FACTS, 'w', encoding='utf-8'), ensure_ascii=False, separators=(',', ':'))
print('details written', nd, 'products updated', np_, 'facts', len(facts))
