#!/usr/bin/env python3
"""
gen_tariffs.py - все тарифы сайта rt-line.ru из тарифы.xlsb одним запуском (раунд 42, 29.10.2026).

Заменяет два скрипта vostok-tarif.store: data/generate_tariffs_from_xlsb.py (клиента) и tools/gen_private_sector.py (раунды
35-36). xlsb читается один раз (раньше - дважды: pandas и pyxlsb, ~4 + 2 мин), pandas не нужен. Файлы - те же, байт в байт:
  tariffs_TN_<рег>.json  - тарифы НП, как у generate_tariffs_from_xlsb.py: номер НП - из cities_index.json по названию
                           (нет - хеш из региона, типа, названия и района), тарифы по категориям - столбец L (услуги);
  private_TN_<рег>.json  - тарифы для частного сектора: столбец T «Доступность в Ч/С» = «Да» (как gen_private_sector.py);
                           стоимость подключения у них - фраза PRIVATE_CONNECTION_FEE (раунд 43, ниже);
  extra_TN_<рег>.json    - НП, которых нет в tariffs_TN по названию («д. Назимово» в cities_index, «Назимово» в xlsb).
Строки «Запрещено» (столбец S) не берутся. Сайт (api/tariffs_city.php) берёт новые файлы сам - кэш тарифов пересоберётся.

Где что лежит (rt-line.ru, пути - от каталога сайта, то есть на уровень выше этого скрипта):
  tools/тарифы.xlsb                          - прайс (класть сюда новый)
  data/address/cities_index.json             - НП для адреса одной строкой (номера НП)
  public_html/data/settlements-index.json    - НП окна выбора города (номера-хеши)
  data/tariffs/                              - сюда пишутся тарифы

Запуск (на хостинге, ~2 мин; после каждой новой тарифы.xlsb):
    python3 ~/rt-line.ru/tools/gen_tariffs.py              записать тарифы
    python3 ~/rt-line.ru/tools/gen_tariffs.py --dry-run    только посчитать и показать
Ключи: --xlsb <файл>, --cities-index <файл>, --settlements <файл> (можно несколько), --out <каталог>.
"""
import argparse
import collections
import datetime
import hashlib
import json
import math
import os
import re
import sys
from collections import defaultdict

SITE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))   # ~/rt-line.ru
SHEET = 'Тарифный навигатор'
# Раунд 43 (31.10.2026): стоимость подключения в частном секторе - не цифрой: она в тарифы.xlsb вложенными Excel-файлами
# (лист «Инстал. платежи»), а столбец R у ЧС пуст. У тарифов ЧС в connection_fee - эта фраза, сайт показывает её вместо суммы
PRIVATE_CONNECTION_FEE = 'Точную стоимость вам сообщит оператор'


# ============================================================================================================================
# 1. Тарифы НП (tariffs_TN) - логика data/generate_tariffs_from_xlsb.py клиента без изменений; значения ячеек - как их отдавал
#    pandas.read_excel(engine='pyxlsb', dtype=str): целое число - «590», дробное - «0.5», пустая ячейка - None
# ============================================================================================================================

# === НАСТРОЙКА СТОЛБЦОВ (0-based) ===
COL = {
    'region_name':      1,
    'city_type':        3,
    'city_name':        4,
    'district':         5,
    'category':        11,
    'tariff_name':     10,
    'tech':            12,
    'speed':           13,
    'fee':             14,
    'promo_fee':       15,
    'promo_time':      16,
    'connection_fee':  17,
    'recommended':     18,
    'tv_channels':     26,
    'description':     62,
    'ad_index':        29,
    # оборудование (пары акция/базовая)
    'stb_promo':       32,
    'stb_base':        33,
    'wifi_med_promo':  37,
    'wifi_med_base':   38,
    'ont_promo':       43,
    'ont_base':        44,
    'dsl_base':        52,
    'wifi_low_promo':  58,
    'wifi_low_base':   59,
}

# === ПОЛНЫЙ СПИСОК РЕГИОНОВ (region_id из cities_index.json) ===
REGION_NAMES = {
    '03': 'Бурятия Республика',
    '04': 'Алтай Республика',
    '14': 'Саха (Якутия) Республика',
    '17': 'Тыва Республика',
    '19': 'Хакасия Республика',
    '22': 'Алтайский край',
    '24': 'Красноярский край',
    '25': 'Приморский край',
    '27': 'Хабаровский край',
    '28': 'Амурская область',
    '38': 'Иркутская область',
    '41': 'Камчатский край',
    '42': 'Кемеровская область',
    '45': 'Курганская область',
    '49': 'Магаданская область',
    '54': 'Новосибирская область',
    '55': 'Омская область',
    '59': 'Пермский край',
    '65': 'Сахалинская область',
    '66': 'Свердловская область',
    '70': 'Томская область',
    '72': 'Тюменская область',
    '74': 'Челябинская область',
    '75': 'Забайкальский край',
    '79': 'Еврейская автономная область',
    '86': 'Ханты-Мансийский автономный округ',
    '87': 'Чукотский автономный округ',
    '89': 'Ямало-Ненецкий автономный округ',
}

# Ключевые корни для поиска в названии региона.
# Порядок важен: более специфичные — раньше,
# чтобы 'Алтайский' не улетел в 'Алтай Республика',
# а 'Сахалин' — в 'Саха (Якутия)'.
REGION_KEYS = [
    ('алтайский',    '22'),
    ('алтай респ',   '04'),
    ('бурят',        '03'),
    ('саха (якут',   '14'),
    ('якут',         '14'),
    ('тыва',         '17'),
    ('хакас',        '19'),
    ('краснояр',     '24'),
    ('примор',       '25'),
    ('хабаров',      '27'),
    ('амурск',       '28'),
    ('иркут',        '38'),
    ('камчат',       '41'),
    ('кемеров',      '42'),
    ('кузбасс',      '42'),
    ('курган',       '45'),
    ('магадан',      '49'),
    ('новосибир',    '54'),
    ('омск',         '55'),
    ('перм',         '59'),
    ('сахалин',      '65'),
    ('свердлов',     '66'),
    ('томск',        '70'),
    ('тюмен',        '72'),
    ('челябин',      '74'),
    ('забайкал',     '75'),
    ('еврейск',      '79'),
    ('ханты',        '86'),
    ('югра',         '86'),
    ('чукот',        '87'),
    ('ямало',        '89'),
    ('ямал',         '89'),
]

HYPHENS = {'-', '—', '–', ''}
FORBIDDEN = {'запрещено'}

# строки, которые pandas.read_excel считал пустыми (na_values по умолчанию)
PANDAS_NA = {'', '#N/A', '#N/A N/A', '#NA', '-1.#IND', '-1.#QNAN', '-NaN', '-nan', '1.#IND', '1.#QNAN', '<NA>', 'N/A', 'NA',
             'NULL', 'NaN', 'None', 'n/a', 'nan', 'null'}


def pandas_cell(v):
    """Ячейка pyxlsb → значение, которое клиентский генератор получал от pandas (dtype=str)."""
    if v is None:
        return None
    if isinstance(v, float):
        if math.isnan(v):
            return None
        i = int(v)
        return str(i) if i == v else str(v)
    s = str(v)
    return None if s in PANDAS_NA else s


def clean_val(val):
    if val is None or (isinstance(val, float) and math.isnan(val)):
        return None
    s = str(val).strip()
    if s.lower() in {'nan', 'none'} or s in HYPHENS:
        return None
    return s


def parse_float(val):
    val = clean_val(val)
    if val is None:
        return 0.0
    try:
        return float(val.replace(',', '.').replace(' ', ''))
    except ValueError:
        return 0.0


def parse_int(val):
    return int(parse_float(val))


def is_recommended(val):
    s = clean_val(val)
    if s is None:
        return True
    return s.lower() not in FORBIDDEN


def get_region_code(region_name):
    """Определяет region_id по названию региона. None — если не опознан."""
    if not region_name:
        return None
    low = str(region_name).lower().strip()

    # 1) точное совпадение с полным названием
    for code, name in REGION_NAMES.items():
        if name.lower() == low:
            return code

    # 2) поиск по ключевым корням (порядок важен)
    for key, code in REGION_KEYS:
        if key in low:
            return code

    return None


def generate_stable_hash(*parts):
    key = '_'.join(str(p) for p in parts)
    return int(hashlib.md5(key.encode('utf-8')).hexdigest()[:10], 16)


def get_city_id(region_code, city_type, city_name, district):
    return str(generate_stable_hash(region_code, city_type, city_name, district))


def cell(row, key):
    idx = COL.get(key)
    if idx is None or idx >= len(row):
        return None
    return row[idx]


def cell_price(row, key):
    v = cell(row, key)
    if v is None or clean_val(v) is None:
        return None
    p = parse_float(v)
    return p if p > 0 else None


def rent_price(row, promo_key, base_key):
    p = cell_price(row, promo_key)
    return p if p is not None else cell_price(row, base_key)


def determine_category(tariff_name, category, tech_value):
    """Категория для JSON: сохраняем category из xlsb, но гарантируем непустую."""
    cat = clean_val(category)
    return cat if cat else 'Без категории'


def group_tariffs_by_category(tariff_list):
    grouped = defaultdict(list)
    for t in tariff_list:
        grouped[t.get('category') or 'Без категории'].append(t)
    return dict(grouped)


class CityTariffs:
    """Тарифы НП - построчно, как цикл df.iterrows() в generate_tariffs_from_xlsb.py."""

    def __init__(self, cities_index):
        self.city_mapping = {}
        for info in cities_index.values():
            city_name = str(info.get('city_name', '')).lower().strip()
            region_id = str(info.get('region_id', '')).strip()
            city_id = info.get('city_id')
            if not city_name or city_id is None:
                continue
            self.city_mapping[(city_name, region_id)] = city_id
            self.city_mapping.setdefault((city_name, None), city_id)
        self.regions_data = defaultdict(lambda: defaultdict(list))
        self.processed = 0
        self.skipped = 0
        self.skip_reasons = defaultdict(int)

    def add(self, idx, row):
        try:
            region_name = clean_val(cell(row, 'region_name'))
            city_name = clean_val(cell(row, 'city_name'))
            if not region_name or not city_name:
                self.skip_reasons['пустой регион/город'] += 1
                self.skipped += 1
                return

            region_code = get_region_code(region_name)
            if region_code is None:
                self.skip_reasons[f'неизвестный регион: {region_name}'] += 1
                self.skipped += 1
                return

            city_type = clean_val(cell(row, 'city_type')) or ''
            district = clean_val(cell(row, 'district')) or ''

            # Фильтр "Запрещено"
            if not is_recommended(cell(row, 'recommended')):
                self.skip_reasons["статус 'Запрещено'"] += 1
                self.skipped += 1
                return

            tariff_name = clean_val(cell(row, 'tariff_name'))
            if not tariff_name:
                self.skip_reasons['пустое имя тарифа'] += 1
                self.skipped += 1
                return

            tech_value = clean_val(cell(row, 'tech')) or ''
            if tech_value and 'ЦТВ' in tech_value.upper() and 'первый мобильный' not in tariff_name.lower():
                self.skip_reasons['ЦТВ (не MVNO)'] += 1
                self.skipped += 1
                return

            # city_id: по справочнику, иначе — по xlsb-данным
            city_key = city_name.lower()
            city_id = self.city_mapping.get((city_key, region_code)) or self.city_mapping.get((city_key, None))
            if city_id is None:
                city_id = get_city_id(region_code, city_type, city_name, district)

            category = determine_category(tariff_name, cell(row, 'category'), tech_value)
            fee = parse_float(cell(row, 'fee'))
            speed = parse_int(cell(row, 'speed'))
            tv_channels = parse_int(cell(row, 'tv_channels'))
            conn_fee = parse_float(cell(row, 'connection_fee'))
            promo_fee_raw = clean_val(cell(row, 'promo_fee'))
            promo_fee = parse_float(promo_fee_raw) if promo_fee_raw is not None else None
            promo_time = clean_val(cell(row, 'promo_time')) if promo_fee_raw is not None else None
            description = clean_val(cell(row, 'description')) or ''

            has_internet = speed > 0
            has_tv = tv_channels > 0
            has_mobile = ('mvno' in category.lower() or 'мобильн' in category.lower()
                          or 'мобильн' in tech_value.lower() or 'mvno' in tech_value.lower()
                          or 'первый мобильный' in tariff_name.lower())

            is_promo = promo_fee_raw is not None or 'тест-драйв' in tariff_name.lower()
            discount = None
            if promo_fee is not None and fee > 0 and promo_fee < fee:
                discount = round((1 - promo_fee / fee) * 100)

            # Аренда оборудования по технологии
            tech_u = tech_value.upper()
            if 'PON' in tech_u:
                router_rental = rent_price(row, 'ont_promo', 'ont_base') or 0
            elif any(x in tech_u for x in ('FTTX', 'FTTB', 'FTTH')):
                router_rental = (rent_price(row, 'wifi_med_promo', 'wifi_med_base')
                                 or rent_price(row, 'wifi_low_promo', 'wifi_low_base') or 0)
            elif 'DSL' in tech_u:
                router_rental = cell_price(row, 'dsl_base') or 0
            else:
                router_rental = (rent_price(row, 'wifi_med_promo', 'wifi_med_base')
                                 or rent_price(row, 'ont_promo', 'ont_base') or 0)

            stb_rental = rent_price(row, 'stb_promo', 'stb_base') or 0

            tariff_id = generate_stable_hash(
                city_id, tariff_name, fee, speed, category, tv_channels, tech_value
            )

            tariff = {
                "id": str(tariff_id),
                "name": tariff_name,
                "category": category,
                "fee": fee,
                "promo_fee": promo_fee,
                "promo_time": promo_time,
                "discount": discount,
                "connection_fee": conn_fee,
                "speed_mbps": speed,
                "tv_channels": tv_channels,
                "is_promo": is_promo,
                "has_internet": has_internet,
                "has_tv": has_tv,
                "has_mobile": has_mobile,
                "description": description,
                "is_all_cities": False,
                "router_rental_fee": router_rental,
                "stb_rental_fee": stb_rental,
                "mobile_gb": None,
                "mobile_min": None,
                "mobile_sms": None,
                "tech": tech_value,
            }

            self.regions_data[region_code][city_id].append(tariff)
            self.processed += 1

        except Exception as e:
            print(f"   ⚠️ строка {idx}: {e}")

    def files(self):
        """{рег: содержимое tariffs_TN_<рег>.json} - в порядке, в котором их писал генератор клиента."""
        out = {}
        for region_code, cities in self.regions_data.items():
            out[region_code] = {city_id: group_tariffs_by_category(tariffs) for city_id, tariffs in cities.items()}
        return out


# ============================================================================================================================
# 2. Тарифы частного сектора (private_TN) и НП, которых нет в tariffs_TN (extra_TN) - tools/gen_private_sector.py без изменений;
#    значения ячеек - как их отдаёт pyxlsb (число - float)
# ============================================================================================================================

# столбцы листа «Тарифный навигатор» (с 0): B регион, C кластер, D тип НП, E НП, K тариф, L услуги, M технология,
# N скорость, O цена, P цена в промо, Q промо-период, R инсталляция (МКД), S размещение, T доступность в Ч/С,
# AA каналов ТВ, AD Гб/мин/SMS, аренда: AG/AH приставка, AL/AM роутер Medium, AR/AS ONT, BA модем DSL, BG/BH роутер Low; BK описание
C_REGION, C_CLUSTER, C_TYPE, C_NAME = 1, 2, 3, 4
C_TARIFF, C_SERVICES, C_TECH, C_SPEED, C_FEE, C_PROMO_FEE, C_PROMO_TIME, C_INSTALL = 10, 11, 12, 13, 14, 15, 16, 17
C_PLACEMENT, C_PRIVATE, C_TV, C_MOBILE = 18, 19, 26, 29
C_STB = (32, 33)
C_WIFI_MED = (37, 38)
C_ONT = (43, 44)
C_DSL = 52
C_WIFI_LOW = (58, 59)
C_DESC = 62

# коды регионов - как в lib/generate_private_houses.py клиента
REGIONS = {
    'Алтайский край': '22', 'Амурская область': '28', 'Архангельская область': '29', 'Астраханская область': '30',
    'Белгородская область': '31', 'Брянская область': '32', 'Владимирская область': '33', 'Волгоградская область': '34',
    'Вологодская область': '35', 'Воронежская область': '36', 'Забайкальский край': '75', 'Ивановская область': '37',
    'Иркутская область': '38', 'Кабардино-Балкарская Республика': '07', 'Калининградская область': '39',
    'Калужская область': '40', 'Камчатский край': '41', 'Карачаево-Черкесская Республика': '09',
    'Кемеровская область': '42', 'Кировская область': '43', 'Костромская область': '44', 'Краснодарский край': '23',
    'Красноярский край': '24', 'Курганская область': '45', 'Курская область': '46', 'Ленинградская область': '47',
    'Липецкая область': '48', 'Магаданская область': '49', 'Москва': '77', 'Московская область': '50',
    'Мурманская область': '51', 'Нижегородская область': '52', 'Новгородская область': '53',
    'Новосибирская область': '54', 'Омская область': '55', 'Оренбургская область': '56', 'Орловская область': '57',
    'Пензенская область': '58', 'Пермский край': '59', 'Приморский край': '25', 'Псковская область': '60',
    'Республика Адыгея': '01', 'Республика Алтай': '04', 'Республика Башкортостан': '02', 'Республика Бурятия': '03',
    'Республика Дагестан': '05', 'Республика Ингушетия': '06', 'Республика Калмыкия': '08', 'Республика Карелия': '10',
    'Республика Коми': '11', 'Республика Крым': '91', 'Республика Марий Эл': '12', 'Республика Мордовия': '13',
    'Республика Саха (Якутия)': '14', 'Республика Северная Осетия-Алания': '15', 'Республика Татарстан': '16',
    'Республика Тыва': '17', 'Республика Хакасия': '19', 'Ростовская область': '61', 'Рязанская область': '62',
    'Самарская область': '63', 'Санкт-Петербург': '78', 'Саратовская область': '64', 'Сахалинская область': '65',
    'Свердловская область': '66', 'Севастополь': '92', 'Смоленская область': '67', 'Ставропольский край': '26',
    'Тамбовская область': '68', 'Тверская область': '69', 'Томская область': '70', 'Тульская область': '71',
    'Тюменская область': '72', 'Удмуртская Республика': '18', 'Ульяновская область': '73', 'Хабаровский край': '27',
    'Ханты-Мансийский автономный округ': '86', 'Челябинская область': '74', 'Чеченская Республика': '20',
    'Чувашская Республика': '21', 'Чукотский автономный округ': '87', 'Ямало-Ненецкий автономный округ': '89',
    'Ярославская область': '76', 'Еврейская автономная область': '79', 'Ненецкий автономный округ': '83',
    'Хакасия Республика': '19', 'Саха (Якутия) Республика': '14', 'Бурятия Республика': '03', 'Алтай Республика': '04',
    'Тыва Республика': '17',
}
# тип НП перед названием: «д. Назимово», «пгт.Подтесово», «тер. СНТ Рябинка», «ж/д_ст. Тайга», «снт Кунчилово»
TYPE_PREFIX = re.compile(r'^(?:[а-я]{1,6}\.|[а-я]{1,3}/[а-я]{1,3}\.?(?=\s)|ж/д[_ ]?[а-я]{1,5}\.?(?=\s)'
                         r'|(?:снт|днт|тсн|сдт|днп|онт|снтсн|тер)(?=\s))\s*')


def txt(v):
    s = '' if v is None else str(v).replace('\xa0', ' ').strip()
    return '' if s == '-' else re.sub(r'\s+', ' ', s)


def norm_name(s):
    """«д. Назимово», «Берёзовский (р-н Кемеровский)», «Объездная дорога18 км» → «назимово», «березовский», «объездная дорога 18 км»."""
    s = re.sub(r'\s*\([^)]*\)\s*$', '', txt(s).lower().replace('ё', 'е'))
    for _ in range(3):   # «тер. СНТ Рябинка» - два типа подряд
        t = TYPE_PREFIX.sub('', s, count=1)
        if t == s:
            break
        s = t
    s = re.sub(r'(?<=[а-я])(?=\d)|(?<=\d)(?=[а-я])', ' ', s)
    return re.sub(r'\s+', ' ', s).strip()


def norm_cluster(s):
    return txt(s).rstrip('. ')


def num(v, cast=float):
    s = txt(v).replace(',', '.')
    try:
        return cast(float(s)) if s else None
    except ValueError:
        return None


def region_code(name):
    name = txt(name)
    if name in REGIONS:
        return REGIONS[name]
    for k, code in REGIONS.items():
        if k in name or name in k:
            return code
    return None


def except_names(e):
    """«Все н.п. Частный сектор за искл. д. Назимово, п. Новоназимово» / «…, кроме г. Ишим» → {'назимово', 'новоназимово'}."""
    m = re.search(r'(?:за\s+искл(?:ючением|\.)?|кроме)\s+(.+)$', txt(e), re.I)
    return {norm_name(x) for x in m.group(1).split(',') if norm_name(x)} if m else set()


# порядок полей тарифа - как в tariffs_TN (раунд 35: ответ tariffs_city.php для прежних НП - байт в байт тот же)
KEYS = ('id', 'name', 'category', 'fee', 'promo_fee', 'promo_time', 'discount', 'connection_fee', 'speed_mbps', 'tv_channels',
        'is_promo', 'has_internet', 'has_tv', 'has_mobile', 'description', 'is_all_cities', 'is_private_house', 'subcluster',
        '_original_city_name', '_except_list', 'router_rental_fee', 'stb_rental_fee', 'mobile_gb', 'mobile_min', 'mobile_sms', 'tech')


def ordered(t):
    return {k: t[k] for k in KEYS if k in t}


def common_fields(r):
    """Поля тарифа, общие для тарифов ЧС и обычных (как в tariffs_TN)."""
    def c(i):
        return r[i] if i < len(r) else None

    def price(i):
        p = num(c(i)) if i is not None else None
        return p if p and p > 0 else None

    def rent(pair):
        return price(pair[0]) or price(pair[1])

    name, services, tech = txt(c(C_TARIFF)), txt(c(C_SERVICES)), txt(c(C_TECH))
    tu = tech.upper()
    if 'PON' in tu:
        router = rent(C_ONT) or 0
    elif 'FTTX' in tu or 'FTTB' in tu or 'FTTH' in tu:
        router = rent(C_WIFI_MED) or rent(C_WIFI_LOW) or 0
    elif 'DSL' in tu:
        router = price(C_DSL) or 0
    else:
        router = rent(C_WIFI_MED) or rent(C_ONT) or 0
    mob = txt(c(C_MOBILE)).split(' ')[0].split('/')
    speed = num(c(C_SPEED), int) or 0
    tv = num(c(C_TV), int) or 0
    return {
        'name': name,
        'category': services or 'ШПД',
        'fee': num(c(C_FEE)) or 0.0,
        'connection_fee': num(c(C_INSTALL)),   # «инсталляция в МКД»; у ЧС - PRIVATE_CONNECTION_FEE (tariff())
        'speed_mbps': speed,
        'tv_channels': tv,
        'description': txt(c(C_DESC)),
        'router_rental_fee': router,
        'stb_rental_fee': rent(C_STB) or 0,
        'mobile_gb': mob[0] if len(mob) == 3 else None,
        'mobile_min': mob[1] if len(mob) == 3 else None,
        'mobile_sms': mob[2] if len(mob) == 3 else None,
        'tech': tu,
    }


def tariff(r, cluster, e, excepts, all_cities, region):
    """Тариф ЧС."""
    t = common_fields(r)
    promo_fee = num(r[C_PROMO_FEE]) if C_PROMO_FEE < len(r) else None
    promo_time = num(r[C_PROMO_TIME], int) if C_PROMO_TIME < len(r) else None
    fee, low = t['fee'], (t['category'] + ' ' + t['name']).lower()
    discount = None
    if promo_fee is not None and fee > 0:
        discount = round((1 - promo_fee / fee) * 100) if promo_fee < fee else 0
    key = '|'.join(str(x) for x in ('ЧС', region, cluster, e, t['name'], txt(r[C_TECH]), t['speed_mbps'], fee, promo_fee))
    t.update({
        'id': str(int(hashlib.md5(key.encode('utf-8')).hexdigest()[:10], 16)),
        'promo_fee': promo_fee,
        'promo_time': str(promo_time) if promo_fee is not None and promo_time else None,
        'discount': discount,
        'is_promo': promo_fee is not None or 'тест-драйв' in low,
        'has_internet': t['speed_mbps'] > 0,
        'has_tv': t['tv_channels'] > 0,
        'has_mobile': 'mvno' in low or 'мобильн' in low or 'первый мобильный' in low,
        'is_all_cities': all_cities,
        'is_private_house': True,
        'connection_fee': PRIVATE_CONNECTION_FEE,   # раунд 43
        'subcluster': cluster,
        '_original_city_name': e,
        '_except_list': sorted(excepts),
    })
    return ordered(t)


def regular(r):
    """Обычный тариф НП (раунд 36): акция - только бесплатный период (тест-драйв, цена в промо 0)."""
    t = common_fields(r)
    promo_fee = num(r[C_PROMO_FEE]) if C_PROMO_FEE < len(r) else None
    promo_time = num(r[C_PROMO_TIME], int) if C_PROMO_TIME < len(r) else None
    promo = promo_fee == 0 or 'тест-драйв' in t['name'].lower()
    services = t['category']
    t.update({
        'id': str(int(hashlib.md5(('%s_%s_%s' % (t['name'], t['tech'], t['speed_mbps'])).encode('utf-8')).hexdigest()[:10], 16)),
        'promo_fee': (promo_fee or 0.0) if promo else None,
        'promo_time': str(promo_time) if promo and promo_time else None,
        'discount': 100 if promo and not promo_fee else None,
        'is_promo': promo,
        'has_internet': 'ШПД' in services,
        'has_tv': 'ТВ' in services,
        'has_mobile': 'MVNO' in services or 'Мобильн' in services,
        'is_all_cities': False,
        'is_private_house': False,
        'subcluster': norm_cluster(r[C_CLUSTER]),
        '_except_list': [],
    })
    return ordered(t)   # _original_city_name - у НП (extra_TN: "n"), его подставляет tariffs_city.php


def scan_row(r, clusters, rules, own_all, shown, names, unknown):
    """Строка листа (без заголовков): НП и кластеры, строки ЧС, обычные тарифы НП."""
    if len(r) <= C_PRIVATE:
        return
    reg = region_code(r[C_REGION])
    if not reg:
        if txt(r[C_REGION]):
            unknown[txt(r[C_REGION])] += 1
        return
    e, cl = txt(r[C_NAME]), norm_cluster(r[C_CLUSTER])
    general = e.lower().startswith('все н')
    nm = norm_name(e)
    if not general and nm:
        names[reg].add(nm)
        shown.setdefault((reg, nm), e)
        if cl and cl.lower() != 'частный сектор':
            clusters[(reg, nm)][cl] += 1
    if not txt(r[C_TARIFF]) or txt(r[C_PLACEMENT]).lower() == 'запрещено':
        return
    if txt(r[C_PRIVATE]).lower() == 'да':
        rules[reg].append(r)
    elif not general and nm:
        own_all[(reg, nm)].append(regular(r))


def categories(t):
    """Категории promo / family / gamer / base."""
    low = t['name'].lower()
    cats = (['promo'] if t['is_promo'] or 'тест-драйв' in low else []) + (['family'] if 'семейн' in low else []) \
        + (['gamer'] if 'игров' in low else [])
    return cats or ['base']


# ============================================================================================================================
# Чтение xlsb, запись, запуск
# ============================================================================================================================

def sheet_rows(xlsb, pick):
    """Строки листа - списки значений pyxlsb, все строки по порядку (и пустые), как pyxlsb rows()."""
    from pyxlsb import open_workbook
    with open_workbook(xlsb) as wb:
        name = pick(wb.sheets)
        if not name:
            sys.exit('в %s нет листа «%s»' % (xlsb, SHEET))
        with wb.get_sheet(name) as sh:
            for row in sh.rows():
                yield [c.v for c in row]


def navigator(sheets):
    return next((s for s in sheets if s == SHEET), None) or next((s for s in sheets if 'навигатор' in s.lower()), None)


def first_sheet(sheets):
    return sheets[0] if sheets else None


def load_json(f):
    with open(f, encoding='utf-8') as h:
        return json.load(h)


def write_file(path, text, mode=None):
    tmp = path + '.tmp'
    with open(tmp, 'w', encoding='utf-8') as f:
        f.write(text)
    if mode is not None:
        os.chmod(tmp, mode)
    os.replace(tmp, path)   # tariffs_city.php не увидит полфайла


def main():
    ap = argparse.ArgumentParser(description=__doc__.split('\n\n')[0])
    ap.add_argument('--xlsb', default=os.path.join(SITE, 'tools', 'тарифы.xlsb'))
    ap.add_argument('--cities-index', default=os.path.join(SITE, 'data', 'address', 'cities_index.json'))
    ap.add_argument('--settlements', action='append', default=None,
                    help='список НП окна выбора города (по умолчанию public_html/data/settlements-index.json)')
    ap.add_argument('--out', default=os.path.join(SITE, 'data', 'tariffs'))
    ap.add_argument('--dry-run', action='store_true')
    a = ap.parse_args()
    settlements = a.settlements or [os.path.join(SITE, 'public_html', 'data', 'settlements-index.json')]
    for f, what in ((a.xlsb, 'прайс'), (a.cities_index, 'cities_index.json')):
        if not os.path.isfile(f):
            sys.exit('нет файла (%s): %s' % (what, f))
    started = datetime.datetime.now()
    print('=== тарифы из %s ===' % a.xlsb)

    cities_index = load_json(a.cities_index)
    city = CityTariffs(cities_index)

    # одно чтение листа: для тарифов НП - значения, как их давал pandas (первая непустая строка - заголовок), для ЧС и НП не из
    # tariffs_TN - как есть, без трёх строк заголовков
    from pyxlsb import open_workbook
    with open_workbook(a.xlsb) as wb:
        one_sheet = first_sheet(wb.sheets) == navigator(wb.sheets)
    clusters = collections.defaultdict(collections.Counter)   # (рег, НП) → кластеры его обычных строк
    rules = collections.defaultdict(list)                     # рег → строки ЧС
    own_all = collections.defaultdict(list)                   # (рег, НП) → обычные тарифы НП (нужны те, которых нет в tariffs_TN)
    shown = {}                                                # (рег, НП) → название, как в xlsb
    names = collections.defaultdict(set)                      # рег → НП из xlsb
    unknown = collections.Counter()
    n = 0
    n_city = -1            # номер строки данных, как индекс df.iterrows()
    for i, raw in enumerate(sheet_rows(a.xlsb, navigator)):
        if i >= 3:
            n += 1
            scan_row(raw, clusters, rules, own_all, shown, names, unknown)
        if one_sheet:
            conv = [pandas_cell(v) for v in raw]
            if all(v is None for v in conv):
                continue   # pandas пропускал пустые строки
            if n_city >= 0:
                city.add(n_city, conv)
            n_city += 1
    if not one_sheet:      # генератор клиента читал первый лист книги - если это не «Тарифный навигатор», читаем и его
        for raw in sheet_rows(a.xlsb, first_sheet):
            conv = [pandas_cell(v) for v in raw]
            if all(v is None for v in conv):
                continue
            if n_city >= 0:
                city.add(n_city, conv)
            n_city += 1
    tn_files = city.files()
    print('1. тарифы НП: строк обработано %d, пропущено %d, областей %d' % (city.processed, city.skipped, len(tn_files)))
    for reason, cnt in sorted(city.skip_reasons.items(), key=lambda x: -x[1])[:15]:
        print('     - %s: %d' % (reason, cnt))
    if not tn_files:
        sys.exit('нет тарифов НП - ничего не записано')

    # номера НП: tariffs_TN (по названию из тарифов), cities_index (адрес одной строкой), settlements-index (выбор города в шапке)
    data_ids = collections.defaultdict(set)    # (рег, НП) → номера в tariffs_TN_<рег>.json
    for reg, content in tn_files.items():
        for cid, cats in content.items():
            for lst in (cats or {}).values() if isinstance(cats, dict) else []:
                for t in lst if isinstance(lst, list) else []:
                    if isinstance(t, dict) and t.get('_original_city_name'):
                        data_ids[(reg, norm_name(t['_original_city_name']))].add(str(cid))
    alt_ids = collections.defaultdict(set)     # (рег, НП) → номера из cities_index и settlements-index
    for c in cities_index.values():
        if isinstance(c, dict) and c.get('city_id') and c.get('city_name'):
            alt_ids[(str(c.get('region_id')), norm_name(c['city_name']))].add(str(c['city_id']))
    for f in settlements:
        for k, v in (load_json(f).items() if os.path.isfile(f) else []):
            if isinstance(v, dict) and v.get('id') and v.get('regionId') and not k.lower().startswith('все н'):
                alt_ids[(str(v['regionId']).zfill(2), norm_name(k))].add(str(v['id']))

    own = {k: v for k, v in own_all.items() if k not in data_ids}   # (рег, НП) → обычные тарифы НП, которого нет в tariffs_TN
    del own_all
    print('2. строк в xlsb: %d, строк ЧС («Доступность в Ч/С» = Да): %d, областей с ЧС: %d, НП в xlsb: %d, из них нет в tariffs_TN: %d'
          % (n, sum(len(v) for v in rules.values()), len(rules), sum(len(v) for v in names.values()),
             sum(1 for reg in names for nm in names[reg] if (reg, nm) not in data_ids)))
    for name, k in unknown.items():
        print('  ! регион не опознан, строки пропущены: %s (%d)' % (name, k))

    stamp = datetime.datetime.fromtimestamp(os.path.getmtime(a.xlsb)).strftime('%Y-%m-%d %H:%M')
    out = collections.OrderedDict()   # имя файла → текст
    for reg, content in tn_files.items():
        out['tariffs_TN_%s.json' % reg] = json.dumps(content, ensure_ascii=False, indent=2)
    for reg in sorted(set(names) | set(rules)):
        universe = names[reg] | {nm for (rg, nm) in data_ids if rg == reg}

        def ids(nm):
            return data_ids.get((reg, nm)) or alt_ids.get((reg, nm)) or set()

        # тарифы ЧС: свои строки НП сильнее общих («Все н.п. …» - по кластеру, «частный сектор» - всем, кроме исключений)
        own_p, common = collections.defaultdict(list), collections.defaultdict(list)
        for r in rules[reg]:
            e, cl = txt(r[C_NAME]), norm_cluster(r[C_CLUSTER])
            if e.lower().startswith('все н'):
                ex = except_names(e)
                anycl = not cl or cl.lower() == 'частный сектор'
                t = tariff(r, '' if anycl else cl, e, ex, True, reg)
                for nm in universe:
                    cnt = clusters.get((reg, nm))
                    if (anycl or (cnt and cnt.most_common(1)[0][0] == cl)) and nm not in ex:
                        common[nm].append(t)
            else:
                own_p[norm_name(e)].append(tariff(r, cl, e, set(), False, reg))
        p_cities, p_tariffs, p_names = {}, {}, set()
        no_id = []
        for nm in sorted(universe | set(own_p)):
            lst = own_p.get(nm) or common.get(nm) or []
            seen, lst_out = set(), []
            for t in lst:
                k = (t['name'], t['tech'], t['speed_mbps'], t['fee'], t['promo_fee'])
                if k not in seen:
                    seen.add(k)
                    lst_out.append(t)
            if not lst_out:
                continue
            if not ids(nm):
                no_id.append(shown.get((reg, nm), nm))
                continue
            lst_out.sort(key=lambda t: (t['fee'], t['name']))
            for t in lst_out:
                p_tariffs[t['id']] = t
                p_names.add(t['name'])
            for cid in sorted(ids(nm)):   # порядок НП в файле - постоянный (у gen_private_sector.py менялся от запуска к запуску)
                p_cities[cid] = [t['id'] for t in lst_out]

        # обычные тарифы НП, которых нет в tariffs_TN (раунд 36)
        x_cities, x_tariffs = {}, {}
        x_names = 0
        for nm in sorted(nm for (rg, nm) in own if rg == reg):
            if not ids(nm):
                no_id.append(shown.get((reg, nm), nm))
                continue
            cats = collections.OrderedDict()
            for t in own[(reg, nm)]:
                for cat in categories(t):
                    lst = cats.setdefault(cat, [])
                    if any((x['name'], x['tech'], x['speed_mbps']) == (t['name'], t['tech'], t['speed_mbps']) for x in lst):
                        continue   # в категории тариф с тем же названием, технологией и скоростью - один
                    lst.append(t)
            ref = {}
            for cat, lst in cats.items():
                keys = []
                for t in lst:
                    k = hashlib.md5(json.dumps(t, ensure_ascii=False, sort_keys=True).encode('utf-8')).hexdigest()[:12]
                    x_tariffs[k] = t
                    keys.append(k)
                ref[cat] = keys
            x_names += 1
            for cid in sorted(ids(nm)):
                if cid not in x_cities:
                    x_cities[cid] = {'n': shown.get((reg, nm), nm), 'c': ref}
        missing = sum(1 for nm in names[reg] if (reg, nm) not in data_ids)
        print('  %s: НП в xlsb %d, нет в tariffs_TN %d (с тарифами - %d); тарифы ЧС: строк %d, НП %d; без номера НП: %d%s'
              % (reg, len(names[reg]), missing, x_names, len(rules[reg]), len(p_cities), len(set(no_id)),
                 (' (' + ', '.join(sorted(set(no_id))[:5]) + ')') if no_id else ''))
        if p_cities:
            out['private_TN_%s.json' % reg] = json.dumps(
                {'_source': 'тарифы.xlsb %s, столбец T «Доступность в Ч/С» = Да' % stamp, '_names': sorted(p_names),
                 'tariffs': p_tariffs, 'cities': p_cities}, ensure_ascii=False)
        if x_cities:
            out['extra_TN_%s.json' % reg] = json.dumps(
                {'_source': 'тарифы.xlsb %s, НП, которых нет в data/tariffs_TN_%s.json' % (stamp, reg),
                 'tariffs': x_tariffs, 'cities': x_cities}, ensure_ascii=False)

    kinds = collections.Counter(f.split('_TN_')[0] for f in out)
    if a.dry_run:
        print('проверка (--dry-run): записалось бы файлов %d (tariffs_TN - %d, private_TN - %d, extra_TN - %d), ничего не записано'
              % (len(out), kinds['tariffs'], kinds['private'], kinds['extra']))
        return
    os.makedirs(a.out, exist_ok=True)
    for f, text in out.items():
        write_file(os.path.join(a.out, f), text, 0o644 if f.startswith('tariffs_TN_') else None)
    for f in sorted(os.listdir(a.out)):   # области, у которых в xlsb больше нет тарифов ЧС / НП не из tariffs_TN
        if re.match(r'^(private|extra)_TN_\d+\.json$', f) and f not in out:
            os.remove(os.path.join(a.out, f))
            print('  убран %s - таких тарифов в xlsb больше нет' % f)
    print('записано в %s файлов: %d (tariffs_TN - %d, private_TN - %d, extra_TN - %d) за %d с; кэш тарифов сайта пересоберётся сам'
          % (a.out, len(out), kinds['tariffs'], kinds['private'], kinds['extra'], (datetime.datetime.now() - started).seconds))


if __name__ == '__main__':
    main()
