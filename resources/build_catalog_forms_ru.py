"""Offline only. Run after updating catalog-title-terms.csv with pymorphy3==2.0.6
and pymorphy3-dicts-ru==2.4.417150.4580142 in an isolated Python environment.
"""

import csv
import json
from pathlib import Path

import pymorphy3


ROOT = Path(__file__).parent
MORPH = pymorphy3.MorphAnalyzer(lang="ru")
CASES = ("nomn", "gent", "datv", "accs", "ablt", "loct")


def normalize(text):
    return text.lower().replace("ё", "е")


def inflections(term):
    """Decline the leading noun group together. Keep dependent words verbatim."""
    words = term.split()
    adjectives = []
    for index, word in enumerate(words):
        readings = [p for p in MORPH.parse(word) if p.is_known and p.tag.case == "nomn"]
        nouns = [p for p in readings if p.tag.POS == "NOUN" and p.tag.animacy == "inan"]
        modifiers = [p for p in readings if p.tag.POS in ("ADJF", "PRTF")]
        if nouns:
            if modifiers or len(nouns) != 1:
                return []
            noun = nouns[0]
            break
        if len(modifiers) != 1:
            return []
        adjectives.append(modifiers[0])
    else:
        return []

    if any(p.tag.number != noun.tag.number or
           (noun.tag.number == "sing" and p.tag.gender != noun.tag.gender)
           for p in adjectives):
        return []

    forms = set()
    for variant in noun.lexeme:
        case, number = variant.tag.case, variant.tag.number
        if case not in CASES or number not in ("sing", "plur"):
            continue
        if number != noun.tag.number and (len(words) > 1 or noun.tag.number == "plur"):
            continue
        features = {case, number}
        if number == "sing":
            features.add(noun.tag.gender)
        if case == "accs" and (number == "plur" or noun.tag.gender == "masc"):
            features.add("inan")
        prefix = [part.inflect(features) for part in adjectives]
        if all(prefix):
            phrase = [part.word for part in prefix] + [variant.word] + words[index + 1:]
            forms.add(normalize(" ".join(phrase)))
    return sorted(forms - {term})


if __name__ == "__main__":
    if pymorphy3.__version__ != "2.0.6" or MORPH.dictionary.meta["source_revision"] != "417150":
        raise RuntimeError("Unexpected analyzer or dictionary version")
    with (ROOT / "catalog-title-terms.csv").open(encoding="utf-8-sig", newline="") as stream:
        terms = sorted({normalize(row["ru"].strip()) for row in csv.DictReader(stream, delimiter=";")})
    forms = {term: values for term in terms if (values := inflections(term))}
    result = {
        "source": "OpenCorpora https://opencorpora.org/ revision 417150 via pymorphy3-dicts-ru 2.4.417150.4580142",
        "license": "CC BY-SA 3.0 https://creativecommons.org/licenses/by-sa/3.0/",
        "changes": "Selected and normalized inflections of catalog glossary terms using pymorphy3 2.0.6",
        "forms": forms,
    }
    with (ROOT / "catalog-title-forms-ru.json").open("w", encoding="utf-8", newline="\n") as stream:
        json.dump(result, stream, ensure_ascii=False, indent=2)
        stream.write("\n")
    print(f"Terms={len(terms)} Inflected={len(forms)} Variants={sum(map(len, forms.values()))}")
