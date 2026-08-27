# -*- coding: utf-8 -*-
"""
Сверка выгрузки клиента с тем, что реально лежит в каталоге Битрикс24.

DEV-ONLY: запускается локально (на хостинге Python нет), нужен openpyxl.

    python tools/goods_diff.py raw_goods.xlsx bitrixGoods.json goods_diff.json

Слева  — raw_goods.xlsx, лист Export: уровень ТОРГОВЫХ ПРЕДЛОЖЕНИЙ.
Справа — ответ crm.product.list / catalog.product.list из портала (ключ result).

Сопоставляем по артикулу: в выгрузке это колонка «Артикул», в портале —
свойство PROPERTY_117. Название и цену сравниваем уже внутри пары, чтобы
поймать карточки, которым достался артикул одного предложения и цена другого.
"""
import json
import sys
import io
from collections import OrderedDict

import openpyxl


def text(value):
    return '' if value is None else str(value).strip()


def article(value):
    """Артикул строкой: из Excel приходит числом, из портала — строкой."""
    if value is None or str(value).strip() == '':
        return ''
    value = str(value).strip()
    return value[:-2] if value.endswith('.0') else value


def price(value):
    if value is None or str(value).strip() == '':
        return None
    try:
        return round(float(value), 2)
    except (TypeError, ValueError):
        return None


def read_excel(path):
    ws = openpyxl.load_workbook(path, data_only=True)['Export']
    rows = list(ws.iter_rows(values_only=True))
    head = [text(c) for c in rows[0]]
    out = []

    for number, row in enumerate(rows[1:], start=2):
        if not any(text(c) for c in row):
            continue
        item = dict(zip(head, row))
        out.append(OrderedDict([
            ('stroka_excel', number),
            ('artikul', article(item.get('Артикул'))),
            ('nazvanie', text(item.get('Торговое предложение'))),
            ('gruppa', text(item.get('Группа'))),
            ('aktivnost', text(item.get('Активность'))),
            ('tsena', price(item.get('Цена продажи'))),
        ]))
    return out


def read_portal(path):
    raw = json.load(io.open(path, encoding='utf-8'))
    rows = raw['result'] if isinstance(raw, dict) else raw
    out = []

    for row in rows:
        prop = row.get('PROPERTY_117') or {}
        out.append(OrderedDict([
            ('id', text(row.get('ID'))),
            ('xml_id', text(row.get('XML_ID'))),
            ('artikul', article(prop.get('value') if isinstance(prop, dict) else prop)),
            ('nazvanie', text(row.get('NAME'))),
            ('tsena', price(row.get('PRICE'))),
            ('valyuta', text(row.get('CURRENCY_ID'))),
            ('aktivnost', text(row.get('ACTIVE'))),
        ]))
    return out


def main(excel_path, portal_path, out_path):
    excel  = read_excel(excel_path)
    portal = read_portal(portal_path)

    by_article = {}
    for item in portal:
        if item['artikul']:
            by_article.setdefault(item['artikul'], []).append(item)

    # Один артикул на две карточки - это дубль в каталоге.
    doubles = []
    for art, cards in by_article.items():
        if len(cards) > 1:
            doubles.append(OrderedDict([('artikul', art), ('kartochki', cards)]))

    matched_ids   = set()
    missing       = []   # есть в выгрузке, нет в портале
    differences   = []   # артикул совпал, содержимое разошлось
    no_article    = []   # строки выгрузки без артикула - сверены по названию и цене

    # Строки без артикула (в выгрузке их две, обе - тёзки LION'S MANE)
    # сопоставляем по паре «название + цена»: другого ключа у них нет.
    by_name_price = {}
    for card in portal:
        if not card['artikul']:
            by_name_price.setdefault((card['nazvanie'], card['tsena']), []).append(card)

    for item in excel:
        if not item['artikul']:
            found = by_name_price.get((item['nazvanie'], item['tsena']), [])
            for card in found:
                matched_ids.add(card['id'])
            no_article.append(OrderedDict([
                ('excel', item),
                ('nashlos_v_portale', found or None),
                ('sopostavleno_po', 'nazvanie + tsena'),
            ]))
            continue

        found = by_article.get(item['artikul'], [])
        if not found:
            missing.append(item)
            continue

        for card in found:
            matched_ids.add(card['id'])

            problems = []
            if card['nazvanie'] != item['nazvanie']:
                problems.append('nazvanie')
            if card['tsena'] != item['tsena']:
                problems.append('tsena')
            if card['valyuta'] and card['valyuta'] != 'BYN':
                problems.append('valyuta')

            if problems:
                differences.append(OrderedDict([
                    ('artikul', item['artikul']),
                    ('chto_ne_tak', problems),
                    ('excel', item),
                    ('portal', card),
                ]))

    extra = [c for c in portal if c['id'] not in matched_ids]

    report = OrderedDict([
        ('sverka', OrderedDict([
            ('vygruzka_klienta', excel_path),
            ('katalog_portala', portal_path),
            ('predlozheniy_v_vygruzke', len(excel)),
            ('kartochek_v_portale', len(portal)),
            ('net_v_portale', len(missing)),
            ('lishnih_v_portale', len(extra)),
            ('rashozhdeniy_v_sovpavshih', len(differences)),
            ('strok_bez_artikula', len(no_article)),
            ('dubley_v_portale', len(doubles)),
            ('rashozhdeniy_tolko_v_nazvanii', sum(1 for d in differences if d['chto_ne_tak'] == ['nazvanie'])),
            ('rashozhdeniy_s_tsenoy', sum(1 for d in differences if 'tsena' in d['chto_ne_tak'])),
        ])),
        ('net_v_portale', missing),
        ('rashozhdeniya', differences),
        ('lishnie_v_portale', extra),
        ('dubli_v_portale', doubles),
        ('bez_artikula', no_article),
    ])

    with io.open(out_path, 'w', encoding='utf-8') as fh:
        json.dump(report, fh, ensure_ascii=False, indent=2)

    for key, value in report['sverka'].items():
        print('%-28s %s' % (key, value))
    print('\nOtchyot: ' + out_path)


if __name__ == '__main__':
    if len(sys.argv) != 4:
        sys.exit(__doc__)
    main(sys.argv[1], sys.argv[2], sys.argv[3])
