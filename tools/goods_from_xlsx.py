# -*- coding: utf-8 -*-
"""
Конвертер выгрузки каталога RetailCRM (xlsx) в goods.json.

ЗАПУСКАЕТСЯ ЛОКАЛЬНО, НЕ НА ХОСТИНГЕ. Это dev-инструмент: на winnerskc.ru нет
ни Python, ни возможности читать xlsx. Результат (goods.json) коммитится и уже
его читает tools/import_goods.php.

    python tools/goods_from_xlsx.py goods_with_prices.xlsx goods.json

Вход — выгрузка уровня ТОРГОВЫХ ПРЕДЛОЖЕНИЙ (колонки: Группа, Торговое
предложение, Артикул, Активность, Цена продажи). Внешнего ID в ней нет, поэтому:

  * ключ синхронизации строки  — «Ключ» = SKU-<Артикул> (артикулы уникальны),
    для строк без артикула — EXT-<Внешний ID товара> из прошлой выгрузки;
  * «Внешний ID товара» подтягивается из старой товарной выгрузки
    (goods.legacy.json) по совпадению артикула, остальные предложения товара
    получают его же через группировку по базовому названию (до « - »).

Зависимость: openpyxl (только локально).
"""
import collections
import io
import json
import re
import sys
from datetime import date

import openpyxl

SHOP = 'Fungiline'
LEGACY = 'goods.legacy.json'


def base_name(name):
    return re.split(r'\s+-\s+', name, 1)[0].strip()


def variant_name(name):
    parts = re.split(r'\s+-\s+', name, 1)
    return parts[1].strip() if len(parts) > 1 else None


def main(src, dst):
    wb = openpyxl.load_workbook(src, data_only=True)
    ws = wb['Export']
    rows = [list(r) for r in ws.iter_rows(values_only=True)]
    header = [str(c).strip() for c in rows[0]]
    data = [r for r in rows[1:] if any(x is not None for x in r)]

    # --- старая товарная выгрузка: единственный источник «Внешний ID» --------
    legacy = json.load(io.open(LEGACY, encoding='utf-8'))['items']
    by_article = {o['Артикул']: o for o in legacy if o['Артикул'] is not None}

    groups = collections.OrderedDict()
    for r in data:
        groups.setdefault(base_name(r[1]), []).append(r)

    # Товар <- предложение: сначала по артикулу, потом по названию товара.
    product_of_group = {}
    for gname, offers in groups.items():
        hits = [by_article[r[2]] for r in offers if r[2] in by_article]
        if len(hits) == 1:
            product_of_group[gname] = hits[0]
        else:
            product_of_group[gname] = None

    items = []
    warnings = []
    for r in data:
        gr, name, article, active, price = r[0], r[1], r[2], r[3], r[4]
        gname = base_name(name)
        product = product_of_group.get(gname)
        match = 'article' if (article is not None and article in by_article) else (
            'product-name' if product else None)

        # Товары-тёзки без артикула (LION'S MANE) разводим по цене.
        if product is None:
            same = [o for o in legacy if o['Название'] == name]
            hit = [o for o in same if o['Цена продажи'] == price]
            if len(hit) == 1:
                product = hit[0]
                match = 'name+price'
                warnings.append(
                    'товар-тёзка без артикула сопоставлен по цене: %s (ext %s, цена %s)'
                    % (name, product['Внешний ID'], price))
            else:
                warnings.append('не удалось сопоставить с прошлой выгрузкой: %s' % name)

        ext_product = product['Внешний ID'] if product else None
        key = ('SKU-%s' % article) if article is not None else (
            ('EXT-%s' % ext_product) if ext_product is not None else None)
        if key is None:
            warnings.append('нет ключа синхронизации (ни артикула, ни внешнего ID): %s' % name)

        offers_in_group = len(groups[gname])
        items.append(collections.OrderedDict([
            ('Ключ', key),
            ('Название', name),
            ('Товар', gname),
            ('Вариант', variant_name(name)),
            ('Артикул', article),
            ('Активность', active),
            ('Магазин', SHOP),
            ('Группа', gr),
            ('Цена продажи', price),
            ('Внешний ID', None),                    # внешнего ID предложения в выгрузке НЕТ
            ('Внешний ID товара', ext_product),
            ('Предложений у товара', offers_in_group),
            # Можно ли отдавать «Внешний ID товара» как offer.externalId в заказ
            # RetailCRM: да — только если у товара ровно одно предложение.
            ('Однозначный externalId', offers_in_group == 1 and ext_product is not None),
            ('Сопоставление', match),
        ]))

    if price_dupes := [k for k, v in collections.Counter(
            i['Ключ'] for i in items if i['Ключ']).items() if v > 1]:
        warnings.append('ДУБЛИ КЛЮЧА: %s' % price_dupes)

    multi = collections.OrderedDict(
        (g, [o[1] for o in v]) for g, v in groups.items() if len(v) > 1)

    out = collections.OrderedDict([
        ('source', src),
        ('sheet', 'Export'),
        ('generated_at', date.today().isoformat()),
        ('level', 'offer'),
        ('legacy_source', LEGACY),
        ('shop', SHOP),
        ('columns', header),
        ('total', len(items)),
        ('products_total', len(groups)),
        ('stats', collections.OrderedDict([
            ('offers_with_price', sum(1 for i in items if isinstance(i['Цена продажи'], (int, float)))),
            ('offers_without_price', sum(1 for i in items if i['Цена продажи'] is None)),
            ('offers_zero_price', sum(1 for i in items if i['Цена продажи'] == 0)),
            ('offers_without_article', sum(1 for i in items if i['Артикул'] is None)),
            ('products_with_variants', len(multi)),
            ('offers_with_unique_external_id', sum(1 for i in items if i['Однозначный externalId'])),
        ])),
        ('products_with_variants', multi),
        ('warnings', warnings),
        ('items', items),
    ])

    with io.open(dst, 'w', encoding='utf-8') as f:
        json.dump(out, f, ensure_ascii=False, indent=2)
        f.write('\n')

    print('%s -> %s: %d предложений, %d товаров, предупреждений %d'
          % (src, dst, len(items), len(groups), len(warnings)))
    for w in warnings:
        print('  ! ' + w)


if __name__ == '__main__':
    main(sys.argv[1] if len(sys.argv) > 1 else 'goods_with_prices.xlsx',
         sys.argv[2] if len(sys.argv) > 2 else 'goods.json')
