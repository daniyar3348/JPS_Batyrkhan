# Хостинг в Казахстане

Где разместить сервер, файлы и резервные копии. Цены прочитаны **28–29.11.2026** на сайтах провайдеров.
Перед заказом их нужно сверить: тарифы меняются, а у Yandex Cloud в справочнике объявлено изменение цен
с 1 января 2027 года.

Что нужно платформе (подробности — в [OPERATIONS.md](OPERATIONS.md), §1 и §2.2):
- **Сервер:**
  - VPS 2 vCPU, 4 ГБ ОЗУ, 40–80 ГБ SSD, публичный IPv4;
  - Ubuntu 24.04 или Debian 12;
  - дата-центр в Казахстане: статья 12 закона РК «О персональных данных и их защите».
- **Два закрытых бакета S3 в Казахстане** — файлы и резервные копии, лучше в разных учётных записях. Бакет файлов должен поддерживать:
  - presigned PUT: браузер загружает файл прямо в бакет;
  - CORS;
  - версионирование;
  - правило жизненного цикла для старых версий.
- **Бакет копий** — S3, совместимый с pgBackRest.

## Рекомендация

| Что | Где | ≈ ₸ в месяц |
|---|---|---|
| Сервер | **Servercore**, регион kz-1 (Алматы, Tier III): 2 vCPU, 4 ГБ, диск 50 ГБ, публичный IP | 18 076 |
| Бакет файлов | **Servercore S3**, kz-1, класс Standard; 20 ГБ и ~20 ГБ исходящего трафика | ≈ 500 |
| Бакет копий | **Yandex Object Storage**, Казахстан (Караганда), класс Standard, **отдельная учётная запись**; ~30 ГБ | ≈ 480 |
| **Итого** | | **≈ 19 000–19 500** |

Сюда не входят:
- домен;
- почтовый провайдер;
- Crossref (см. §19.3 [архитектуры](ARCHITECTURE.md)).

Cloudflare, Sentry и внешняя проверка доступности работают на бесплатных тарифах.

**Почему Servercore:**
- прайс опубликован самим провайдером;
- дата-центр уровня Tier III;
- образы Ubuntu 24.04 и Debian 12 есть, оплата в тенге;
- в документации S3 описаны presigned-ссылки, CORS и версионирование.

**Почему копии у Yandex:**
- другой провайдер и другой город: авария или блокировка учётной записи у одного не затрагивает другого;
- версионирование и правила жизненного цикла описаны в документации;
- первые 100 ГБ исходящего трафика в месяц бесплатны, поэтому ежемесячное проверочное восстановление ничего не стоит.

**Бюджетный вариант:**
- сервер и бакет файлов — Cloupard (Алматы): ≈ 11 840 ₸ за сервер, 8,5 ₸ за ГБ, трафик и запросы бесплатны;
- копии — так же у Yandex;
- итого ≈ 12 500 ₸ в месяц.

Но Cloupard публично не описывает presigned-ссылки, CORS, версионирование и жизненный цикл. Без presigned PUT
и CORS загрузка рукописей не заработает. Поэтому берите его только после проверки на пробном периоде
(по калькулятору — 7 дней); как проверять — ниже.

## Сервер: 2 vCPU / 4 ГБ / 40–80 ГБ

Суммы для Servercore, Yandex и Cloupard посчитаны из цен за единицу: процессор, память, диск, IP. Готовые
тарифы с ценой публикуют только PS.kz, FST.kz и Hoster.kz.

| Провайдер | Конфигурация | ₸ в месяц | НДС | Дата-центр | Ubuntu 24.04 / Debian 12 |
|---|---|---|---|---|---|
| **Servercore** (kz-1) | Standard Line: 2 vCPU, 4 ГБ, 50 ГБ, IP | **≈ 18 076**; с диском 40 ГБ ≈ 17 421 (на 730 ч) | 0 %: в калькуляторе указано «Astana-Hub, сертификат № 1416» | Алматы, Tier III | есть оба |
| **Yandex Cloud** (Казахстан) | Intel Ice Lake, 2 vCPU (100 %), 4 ГБ, SSD 50 ГБ, IP | **≈ 25 629**; с долей vCPU 50 % ≈ 20 707, 20 % ≈ 18 321 (на 720 ч) | включён | Караганда | есть оба |
| **Cloupard** | Universal, vCPU 100 %, 2/4, Standard SSD 50 ГБ, IP | **11 840** за 30 дней; тариф Basic (vCPU ≤ 50 %) — 10 920 | не указан | Алматы, 2 площадки | заявлены Ubuntu и Debian, версии не проверены |
| **Hyper Cloud** (Beeline KZ) | 2 vCPU, 4 ГБ, NVMe 50 ГБ, IP | **17 000** без НДС (≈ 19 720 с НДС 16 %) | не включён | на сайте не указан | не указано |
| **PS.kz** | Basic-3: 4 разделяемых CPU, 4 ГБ, SSD 80 ГБ, IPv4 | **14 450**; в корзине 16 915, видимо, с резервной копией, включённой по умолчанию | не указан | Алматы, Астана или Ташкент — город VPS не указан | **нет**: только Debian 10/11 и Ubuntu 20.04/22.04 |
| **FST.kz** | VPS Premium 50C: 3 vCPU, 4 ГБ, NVMe 50 ГБ, IPv4 | **10 750** (109 650 в год) | не указан | «Казахстан», Tier III, город не назван | заявлены Ubuntu и Debian, версии не указаны |
| **Hoster.kz** | Cloud 4-4-100: 4 vCPU, 4 ГБ, 100 ГБ | **12 400** | не включён | компания в Караганде, дата-центр не подтверждён | неизвестно |

**Оговорки:**
- **Hoster.kz.** Цена взята только у агрегатора WHTop (обновлено 27.08.2026): сайт провайдера закрыт от автоматических запросов.
- **Доля vCPU.** Вариант с долей 20–50 % у Yandex и Cloupard дешевле. Платформе его, скорее всего, хватит: образы собирает CI, а не сервер. Но при всплесках нагрузки (вход многих пользователей, публикация выпуска) процессор будет ограничен.

**Не удалось проверить:**
- QazCloud: цены только по запросу;
- VPS.kz: сайт не отвечал;
- 2day.kz и ProfIT: соединение сбрасывалось;
- Kcell, Gals и IT Park: публичных тарифов нет;
- Timeweb Cloud: регион kz-1 в Алматы есть, но цены в рублях;
- Serverspace: регион в Алматы есть, но цены в евро, и страницу не удалось прочитать;
- 24saas.kz: страницу не удалось прочитать;
- ServerMall: облако во Франкфурте, не подходит.

## Хранилище S3

| Провайдер | Дата-центр | Хранение, ₸ за ГБ в месяц | Запросы | Исходящий трафик | НДС | Presigned / CORS / версии / жизненный цикл |
|---|---|---|---|---|---|---|
| **Yandex Object Storage** | Караганда | Standard 16,675 (первый ГБ бесплатно); Cold 8,907; Ice 4,454 (минимум 12 мес.) | PUT, POST, LIST — 3,99 ₸ за 1 000 (первые 10 тыс. бесплатно); GET, HEAD — 3,26 ₸ за 10 000 (первые 100 тыс. бесплатно) | первые 100 ГБ бесплатно, дальше ≈ 12,69 ₸ за ГБ | включён | все четыре описаны в документации |
| **Servercore** (kz-1) | Алматы, ДЦ Kazteleport «Сайрам» | Standard 15,60; Cold 11,40 | GET, HEAD — 4 ₸ за 10 000; PUT, POST, COPY — 4 ₸ за 1 000 (в Cold — 7 ₸) | 9,24 ₸ за ГБ | на странице S3 не указан | presigned — да (пример только для GET); CORS — да; версии — да, есть и Object Lock; жизненный цикл — только «время жизни объекта» |
| **PS.kz** | Алматы или Астана; регион бакета нужно уточнить: в сети есть и Ташкент | Универсальное 12,53; Архивное 8,08 | PUT, LIST, COPY — 3,06 ₸ за 1 000; GET — 3,06 ₸ за 10 000 | 6,32 ₸ за ГБ | не указан | CORS — **только для публичных объектов**; удаление по сроку — да; версии — только упоминание в рекламе; presigned — не найдено |
| **Cloupard** | Алматы | 8,5 за 30 дней, объём округляется вверх до целого ГБ | бесплатно | бесплатно | не указан | ничего из четырёх публично не описано |
| **Hyper Cloud** | Алматы, по сообщению в новостях | 15 | не указано | не указано | не включён | не описано |

**Что это значит для платформы:**
- **PS.kz не подходит для бакета файлов.** Бакет закрытый, а CORS у них работает только для публичных объектов, поэтому браузер не сможет загрузить рукопись. Для копий PS.kz подошёл бы, если бакет в Казахстане.
- **Жизненный цикл у Servercore.** Полноценные правила S3 в документации не найдены, поэтому правило «удалять старые версии через 30 дней» может оказаться недоступным. Это не критично: старые версии можно просто хранить, 20 ГБ стоят ≈ 300 ₸ в месяц.
- **Другие хранилища:**
  - Megahost (Актау): пакеты 50 ГБ за 1 000 ₸ и 100 ГБ за 1 500 ₸;
  - Cloud24: от 1 ТБ за 15 000 ₸;
  - SmartCloud: от 2 668 ₸ за 100 ГБ;
  - NLS: 90 ₸ за ГБ без НДС;
  - QazCloud: цены по запросу;
  - Mnogoweb: **не подходит**, по их собственному описанию версионирования нет.

  Возможности S3 у этих провайдеров не проверялись.

## Перед договором

**Уточнить у провайдера:**
- **Servercore:** действует ли 0 % НДС для вашего договора;
- **Cloupard, FST.kz, PS.kz:** включён ли НДС в цену;
- **PS.kz:** в каком городе будет бакет;
- **Yandex:** коснётся ли объявленное изменение цен с 1 января 2027 года Казахстана;
- **у всех:** адрес S3 (endpoint) и регион, поддерживается ли адресация `path`. Эти значения вписываются в `.env`: `JPS_S3_ENDPOINT_URL`, `JPS_S3_REGION`, `PGBACKREST_S3_*`.

**Проверить на пробном периоде или в первый день** (особенно у провайдеров, где возможности S3 не описаны):

1. Создать бакет, включить версионирование и задать CORS из §2.2 [OPERATIONS.md](OPERATIONS.md).
2. Запустить платформу и подать тестовую рукопись с файлом. Если загрузка не идёт, в консоли браузера видна ошибка CORS или подписи.
3. Скачать файл из рабочего пространства: проверяется presigned GET.
4. Перезаписать или удалить тестовый объект и восстановить предыдущую версию.
5. Для бакета копий:

```bash
./ops.sh backup full
```

```bash
./ops.sh restore-drill
```

## Источники

Страницы прочитаны 28–29.11.2026. Таблицы цен Yandex Cloud, Servercore, PS.kz и Cloupard сайт строит
JavaScript-кодом, поэтому цены взяты из тех же адресов, откуда их загружают сами страницы. Они указаны ниже.

**Yandex Cloud**
- Прайс хранилища: https://yandex.cloud/api/priceList/getPriceList?installationCode=kz&currency=KZT&services=dt0li5qddoc5cad2n6br
- Прайс серверов: тот же адрес с `services=dt02pas77ftg9h3f2djj`
- Цены и регионы:
  - https://yandex.cloud/ru-kz/docs/storage/pricing
  - https://yandex.cloud/ru-kz/docs/vpc/pricing
  - https://yandex.cloud/ru-kz/docs/overview/concepts/geo-scope
  - https://yandex.cloud/ru-kz/docs/overview/concepts/region
- Возможности S3:
  - https://yandex.cloud/ru-kz/docs/storage/concepts/pre-signed-urls
  - https://yandex.cloud/ru-kz/docs/storage/concepts/cors
  - https://yandex.cloud/ru-kz/docs/storage/concepts/versioning
  - https://yandex.cloud/ru-kz/docs/storage/concepts/lifecycles
- Образы:
  - https://yandex.cloud/ru-kz/marketplace/products/yc/ubuntu-24-04-lts
  - https://yandex.cloud/ru-kz/marketplace/products/yc/debian-12

**Servercore**
- Услуги:
  - https://servercore.com/services/object-storage/
  - https://servercore.com/services/cloud-servers/
- Прайс: https://api.servercore.com/prices/vpc?currency=kzt&without_hidden=true
- Калькулятор (отсюда пометка про 0 % НДС): https://servercore.com/wp-content/themes/servercore-wordpress/servercore-wordpress/hyper-calculator/cloud/index.js
- Документация S3:
  - https://docs.servercore.com/s3/about/s3-availability-by-location/
  - https://docs.servercore.com/s3/buckets/cors/
  - https://docs.servercore.com/s3/buckets/versioning/
  - https://docs.servercore.com/s3/objects/obtain-link-to-object/
  - https://docs.servercore.com/s3/buckets/limits/
- Образы: https://docs.servercore.com/cloud-servers/images/about-images/

**PS.kz**
- VPS:
  - https://www.ps.kz/ru/hosting/vps
  - https://fusion.ps.kz/vps/getTariffsPrices
- Хранилище:
  - https://www.ps.kz/ru/hosting/cloud-storage
  - https://fusion.ps.kz/storage/getCalculatorInfo
- Дата-центры:
  - https://www.ps.kz/ru/about/data-center
  - https://www.ps.kz/ru/hosting/vpc
- База знаний:
  - https://www.ps.kz/faq/oblachnaya-platforma-ps-cloud/storage/bucket-params
  - https://www.ps.kz/faq/oblachnaya-platforma-ps-cloud/storage/kak-rabotaet-vremya-zhizni-obuektov-v-s3
  - https://www.ps.kz/faq/hosting/oblachnye-vps/cpu-sharing-detailed

**Cloupard**
- https://cloupard.kz/s3
- https://cloupard.kz/kvm
- https://cloupard.kz/server

**Остальные**
- Hyper Cloud:
  - https://hypercloud.kz/
  - сообщение о запуске: https://digitalbusiness.kz/2025-10-10/v-strane-poyavilsya-noviy-oblachniy-provayder-ot-beeline-kazahstan-podrobnosti/ (видели только его пересказ в поиске)
- FST.kz: https://fst.kz/vps/compare
- Hoster.kz, через агрегатор:
  - https://www.whtop.com/plans/hoster.kz/155167
  - https://www.whtop.com/plans/hoster.kz/155166
- Хранилища:
  - Megahost: https://megahost.kz/storage/
  - Cloud24: https://cloud24.kz/tariffs/cloud-storage/s3/
  - SmartCloud: https://smartcloud.kz/ru/cloud-services/s3/
  - Mnogoweb: https://mnogoweb.kz/s3.html
  - NLS: https://nlscloud.kz/b2b/server/cloud-s3
- QazCloud: https://www.qazcloud.kz/calculator
- Timeweb Cloud: https://timeweb.cloud/services/vds-vps
- Serverspace: https://serverspace.io/services/vps-server/vps-in-kazakhstan/
