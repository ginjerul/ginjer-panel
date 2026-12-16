"""Writes expected.json: what Python's tomllib reads from each fixture, as dotted path -> value.
Keys inside [[table arrays]] are left out (the PHP reader only marks them). Run: python3 make_expected.py"""
import json, os, tomllib

here = os.path.dirname(os.path.abspath(__file__))
out = {}
for name in sorted(os.listdir(here)):
    if not name.endswith(".toml"):
        continue
    doc = tomllib.load(open(os.path.join(here, name), "rb"))
    flat = {}

    def walk(prefix, v):
        if isinstance(v, dict):
            for k, x in v.items():
                walk(prefix + [k], x)
        elif isinstance(v, list) and v and all(isinstance(i, dict) for i in v):
            return
        else:
            flat[".".join(prefix)] = v

    walk([], doc)
    out[name] = flat
json.dump(out, open(os.path.join(here, "expected.json"), "w"), indent=1, sort_keys=True)
print("wrote", len(out), "files")
