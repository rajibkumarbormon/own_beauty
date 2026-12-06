# Own Beauty BD — Google titles for every product: the full product name (no words dropped, so every
# search word stays) + "Price in Bangladesh" (or "Price in BD" when the name is long).
# The site adds " | Own Beauty BD" itself. Also removes invisible characters from names.
# Run from the repository root: python3 seed/seo-titles.py
import json, glob, re, collections
ZW = re.compile('[​-‏⁠﻿]')
UNIT = {'ml': 'ml', 'g': 'g', 'gm': 'g', 'gms': 'g', 'oz': 'oz', 'pcs': 'pcs', 'pc': 'pc', 'l': 'L', 'kg': 'kg'}
def tidy(n):
    n = re.sub(r'\s*\|?\s*International Version\s*', ' ', n, flags=re.I)
    n = re.sub(r'\s+[:|]\s+', ' ', n)
    n = re.sub(r'\s+[–-]\s+(?=\(?\d)', ' ', n)
    n = re.sub(r'\(\s*(\d+(?:\.\d+)?)\s*(ml|gms?|gm|g|oz|pcs|pc|l|kg)\s*\)', lambda m: m.group(1) + UNIT[m.group(2).lower()], n, flags=re.I)
    return re.sub(r'\s{2,}', ' ', n).strip(' -–,|')
n_t = n_z = 0; seen = collections.Counter()
P = {f: json.load(open(f)) for f in glob.glob('data/products/*.json')}
for f, p in P.items():
    old = dict(p)
    for k in ('n', 'seoTitle', 'seoDesc', 'd'):
        if isinstance(p.get(k), str) and ZW.search(p[k]): p[k] = ZW.sub('', p[k])
    name = tidy(p['n'])
    t = f'{name} Price in Bangladesh'
    if len(t) > 70: t = f'{name} Price in BD'
    p['seoTitle'] = t; seen[t.lower()] += 1
    if p != old:
        n_z += any(ZW.search(str(old.get(k, ''))) for k in ('n', 'seoTitle', 'seoDesc', 'd'))
        n_t += old.get('seoTitle') != t
        json.dump(p, open(f, 'w', encoding='utf-8'), ensure_ascii=False, separators=(',', ':'))
print('titles changed', n_t, 'invisible characters removed', n_z, 'duplicate titles', sum(v - 1 for v in seen.values() if v > 1))
