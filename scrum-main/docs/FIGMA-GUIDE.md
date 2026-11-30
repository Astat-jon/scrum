# Figma: что сделать руками (Канбан, лаб. 9)

Файл Figma создаётся только в вашем аккаунте. Здесь все значения готовы, остаётся повторить их в Figma.
Эталон для сверки: откройте `docs/09-design/html-preview/*.html` в браузере (серые версии: `*.wire.html`).

## 0. Проверьте маршруты

Я взял маршруты `/login`, `/boards`, `/boards/{id}`, `/tasks/{id}`, `/tasks/create`.
Если в вашем ТЗ (лаб. 8) они называются иначе, переименуйте фреймы в Figma и маршруты в `ui-kit.md`.

## 1. Файл и страницы

Drafts → New design file → `Канбан — дизайн`. Страницы: `01 Flow`, `02 Wireframes`, `03 UI-kit`, `04 Mockups`.

## 2. User flow (страница 01 Flow)

- manager: `/login` → `/boards` → `/boards/{id}` → `/tasks/create` → [Создать задачу] → `/boards/{id}` («Задача создана»)
- member: `/login` → `/boards` → `/boards/{id}` → `/tasks/{id}` → [Сменить статус] → `/boards/{id}`

## 3. Вайрфреймы (страница 02)

Frame (F) → Desktop 1440 × 1024, сетка: Columns, Count 12, Type Center, Width 88, Gutter 24.
Фреймы: `login`, `boards`, `boards-id`, `tasks-id`, `tasks-create`. Серые блоки, текст настоящий.
Сверяйтесь с `wireframes/*.png`.

## 4. Стили (страница 03)

Цвета (Fill → иконка стилей → «+»): `color/primary #0D6EFD`, `color/success #198754`, `color/warning #FFC107`,
`color/danger #DC3545`, `color/text #212529`, `color/muted #6C757D`, `color/border #DEE2E6`, `color/bg #F8F9FA`.

Текст, шрифт Noto Sans: `text/h1 32/40 SemiBold`, `text/h2 24/32 SemiBold`, `text/body 16/24 Regular`, `text/small 14/20 Regular`.
Проверьте кириллицу строкой «Гуломов Джамшед, Неъматов, Бахтиёр, Й, Щ».

## 5. Компоненты (Shift+A, затем Ctrl+Alt+K)

- **Button**: padding 10/16 (высота 44), радиус 6. Свойства: Type = Primary / Secondary / Danger, State = Default / Hover (на 10 % темнее) / Disabled (50 %), текстовое свойство Label.
- **Input**: вертикальный Auto Layout, gap 4: подпись (text/small), поле 44 px (рамка color/border, радиус 6, padding 12, Fill container), строка подсказки/ошибки. State = Default / Focus (рамка primary 2 px) / Error (рамка и текст danger, «Срок не может быть раньше сегодняшней даты») / Disabled.
- **TaskCard** на Auto Layout: вертикально, gap 8, padding 16, белый фон, рамка color/border, радиус 8. Внутри: название (body SemiBold), описание (small, color/muted), строка «бейдж приоритета + срок», строка «круг-аватар 32 + имя». Проверьте: длинное название растягивает карточку.
- **Badge**: padding 4/8. «Средний» на color/warning с тёмным текстом, остальные с белым.

## 6. Макеты (страница 04)

Пять экранов Desktop 1440 из компонентов и стилей (сверка с `screens/*.png`) и один Mobile: iPhone 14 (390 × 844), сетка 4 колонки Stretch, margin 16, gutter 16, фильтр над списком колонок.
Колонки доски: `К выполнению`, `В работе`, `Готово`, каждая шириной 4 колонки сетки.

## 7. Прототип (Shift+E)

Не меньше 5 переходов, On click → Navigate to → Instant:

1. «Войти» → `boards`
2. Карточка доски «Лабораторные работы» → `boards-id`
3. «Создать задачу» → `tasks-create`
4. Карточка задачи → `tasks-id`
5. «Назад» / «Отмена» → Back
6. «Создать задачу» в форме → Open overlay с фреймом «Задача создана» (Top center, Close when clicking outside)

У `login` задайте Flow starting point, имя потока «Создание задачи». Пройдите Present до конца.

## 8. Доступность

Плагин Stark или Contrast: белый на primary (4.50), muted на белом (4.69), белый на warning (1.63, не проходит, поэтому текст тёмный).
Высота кнопок и полей 44 px, подпись у каждого поля, статус словом.

## 9. Экспорт и сдача

1. Share → Anyone with the link — can view → Copy link. Вставьте ссылку на файл и на Present в `docs/09-design/ui-kit.md` вместо `<ссылка ...>`.
2. Выделите макеты → Export → PNG 1x. Сохраните в `docs/09-design/screens/` с теми же именами (`login.png`, `boards.png`, `board.png`, `task.png`, `task-create.png`, `board-mobile.png`, `board-toast.png`, `ui-kit.png`). Это заменит мои HTML-превью вашими экспортами из Figma.
3. Из корня репозитория: `bash push.sh`
