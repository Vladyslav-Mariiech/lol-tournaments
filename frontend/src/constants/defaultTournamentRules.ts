export interface TournamentRulesMap {
  ru?: string | null
  en?: string | null
}

export interface RuleChapter {
  index: number
  title: string
  body: string
}

export const DEFAULT_ACE_RULES_RU = `## 0. Регистрация и чек-ин
Подавая заявку на участие в турнире, вы автоматически подтверждаете, что ознакомились с данным регламентом, понимаете его и полностью соглашаетесь соблюдать все его пункты. Незнание правил не освобождает от ответственности за их нарушение.

### 0.1. Требования к аккаунту
Основной аккаунт участника должен быть не ниже 60 уровня на любом из серверов — RU или EUW. Участники обязаны прикладывать свои основные игровые аккаунты.
Использование смурф-аккаунтов, чужих аккаунтов, передача своего аккаунта третьим лицам либо участие другого игрока вместо зарегистрированного участника запрещены.

### 0.2. Критерии оценки драфт-рейтинга
При оценке заявки ваш рейтинг может быть повышен или понижен исходя из совокупности следующих факторов:
- общий опыт игры в соревновательном формате;
- текущий ранг;
- сервер, на котором получен ранг, включая RU, EUW, EUNE, TR, KR, TW и другие серверы;
- наличие длительного периода неактивности;
- статистику аккаунта, в том числе информацию с OP.GG и аналогичных статистических ресурсов;
- соотношение текущего и пикового рейтинга игрока;
- количество сыгранных рейтинговых матчей;
- основную игровую роль участника;
- статистические показатели и фактический уровень игры;
- прошлые результаты игрока в турнирах;
- мнение капитанов;
- собственную аргументированную оценку участником своего уровня игры;
- иные обстоятельства, непосредственно влияющие на объективную оценку игрового уровня;
- формальный ранг аккаунта сам по себе не гарантирует присвоение участнику идентичного турнирного ранга.
Именно эти критерии учитываются при индивидуальной корректировке стоимости игрока, упомянутой в п. 1.6.

### 0.3. Формирование турнирной таблицы
Количество сформированных команд зависит от общего числа зарегистрированных игроков (ориентировочно от 48 до 84–90 и более человек):
- 8 команд: 40 основных игроков + до 8 запасных (всего до 48 игроков).
- 10 команд: 50 основных игроков + до 10 запасных (всего до 60 игроков).
- 12 команд: 60 основных игроков + до 12 запасных (всего до 72 игроков).
- 14 команд: 70 основных игроков + до 14 запасных (всего до 84 игроков).

### 0.4. Чек-ин
Чек-ин — это подтверждение своего участия в турнире («Я участвую в турнире!»). Подтверждение производится на сайте или в отдельной ветке канала турнира после оценки вашего ELO-рейтинга. Необходимо подтвердить участие до закрытия окна чек-ина.

## 1–2. Формат, стоимость рангов и лобби
### 1.1. Полномочия организатора
Организатор вправе решать спорные ситуации, не определённые данным регламентом.

### 1.2. Формат турнира
Турнир проводится в формате 5v5 Double Elimination (двойное выбывание):
- Верхняя сетка (виннер-сетка) — здесь начинают все команды. Проигравшие после первого матча переходят в нижнюю сетку, но сохраняют право на одну ошибку.
- Нижняя сетка («лузерка») — сюда попадают проигравшие из верхней сетки. Права на ошибку здесь уже нет: любое поражение означает окончательный вылет из турнира.

### 1.3. Присутствие в Discord
Каждый участник турнира обязан находиться в Discord ACE с момента заполнения формы регистрации и до окончания турнира.

### 1.4. Режим игры и способ драфта
Турнир проводится в режиме «Ущелье Призывателей». Драфт команд проходит либо через сайт, либо непосредственно в клиенте League of Legends — при создании лобби нужно выбрать формат «Выбор для турнира».

### 1.5. Состав команды и бюджет капитана
Каждая команда состоит из 5 игроков, включая капитана. Каждый капитан получает установленный бюджет (по умолчанию 43 очка) на формирование своей команды, включая самого себя.

### 1.6. Стоимость игроков по рангу
Стоимость определяется по рангу, присвоенному по итогам оценки эло (производится за сутки до драфта):
| Ранг | Стоимость (очки) |
| Претендент | 18 |
| Грандмастер | 14 |
| Мастер | 9 |
| Алмаз | 7 |
| Изумруд | 3 |
| Платина | 2 |
| Золото | 1 |
Стоимость игрока может быть скорректирована индивидуально исходя из критериев, перечисленных в п. 0.2. Мастера, грандмастера и претенденты рассматриваются индивидуально, указанные очки определены средним значением.

### 2.1–2.3. Формат серий, лобби и задержка трансляции
Все игры, кроме финала, проходят в формате Bo1. Финал турнира проходит в формате Bo3 Fearless Draft (драфт проводится через сайт).
Тип игры — «Выбор для турнира» (если драфт проводился на сайте — разрешается «Режим выбора»). Наблюдатели допускаются только для тех, кто ведёт комментирование турнира на Twitch.tv, с задержкой трансляции 3 минуты (180 секунд).
Настройка задержки в OBS:
1. Файл → Настройки
2. Расширенные
3. Задержка потока → поставить галочку «Включить»
4. Длительность — 180 секунд
5. Применить → Сохранить

### 2.4–2.7. Замены между картами, выбор стороны и голос
- Замены разрешены только между матчами (или между картами в финале). Во время стадии драфта или самой игры замены строго запрещены (исключение — технические неполадки).
- Игроки обязаны использовать свои основные аккаунты. Использование смурф-аккаунтов или передача аккаунта третьим лицам категорически запрещены.
- Перед началом матча сторона определяется посредством онлайн-подбрасывания монеты или с помощью бота roll d100. Победитель подбрасывания получает право первым выбрать сторону.
- Во время проведения матча все участники команды обязаны находиться в голосовом канале Discord ACE, созданном капитаном команды. Отсутствие игрока в голосовом канале во время матча без уважительной причины может рассматриваться как нарушение регламента.

## 3–4. Правила драфта и бюджет капитана
### 3.1–3.4. Организация драфта и закрепление игроков
- Драфт проводится в заранее назначенное время.
- Если капитан заранее предупредил организатора о невозможности присутствовать на драфте, организатор назначает ему замену.
- Если капитан не предупредил организатора и не явился на драфт, организатор вправе заменить капитана без его согласия.
- После выбора игрок автоматически закрепляется за своей командой. Обмен выбранными игроками между командами запрещён.

### 3.5. Порядок выбора игроков по раундам
Порядок выбора игроков определяется по утверждённому рангу капитанов — от самого низкого ранга к самому высокому в 1 раунде:
- Раунд 1: 1 ➔ 2 ➔ 3 ➔ 4 ➔ 5 ➔ 6 ➔ 7 ➔ 8
- Раунд 2: 5 ➔ 6 ➔ 7 ➔ 8 ➔ 1 ➔ 2 ➔ 3 ➔ 4
- Раунд 3: 4 ➔ 3 ➔ 2 ➔ 1 ➔ 8 ➔ 7 ➔ 6 ➔ 5
- Раунд 4: 8 ➔ 7 ➔ 6 ➔ 5 ➔ 4 ➔ 3 ➔ 2 ➔ 1*
*В зависимости от количества команд порядок выбора игроков может быть скорректирован по усмотрению организатора.

### 4. Ограничение по очкам (бюджет капитана)
Во время драфта капитан обязан рассчитывать бюджет так, чтобы после каждого выбора оставалась возможность добрать оставшихся игроков.
Пример: у капитана осталось 10 очков, нужно выбрать ещё двух игроков. Запрещено брать игрока ранга «Мастер» (9 очков), оставляя 1 очко, если среди свободных игроков нет игроков стоимостью 1 очко — иначе собрать полный состав станет невозможно.
Капитан не может совершить пик, после которого он гарантированно не сможет добрать состав из оставшихся свободных игроков в рамках бюджета. Организатор проверяет и подтверждает каждый пик. Если выбор делает дальнейший набор состава невозможным, организатор вправе отменить этот пик и попросить капитана выбрать другого игрока.

## 5 и 7. Замены и исключение игрока
### 5. Правила замены игроков
Замена игрока допускается только в случае, если участник не может принять участие в турнире или продолжить играть:
- 5.1. Если в списке запасных есть игрок нужной роли с таким же утверждённым рангом, капитан обязан произвести замену именно этим игроком. Поиск замены вне списка участников в этом случае не допускается.
- 5.2. Замена игроком вне списка участников разрешается только при отсутствии в списке запасных игрока, одновременно соответствующего нужной роли и рангу заменяемого.
- 5.3. При замене игроком «со стороны» его ранг определяется организатором совместно с комиссией, после чего игроку присваивается стоимость в очках согласно системе оценки турнира. После любой замены команда обязана уложиться в лимит очков. Перед утверждением замены капитан обязан уведомить остальных капитанов о предлагаемом игроке. Итоговый ранг игрока утверждается организатором с учётом мнения капитанов и является окончательным.
- 5.4. Если у команды нет в таблице запасного игрока нужного ранга и роли, она вправе заменить его игроком более высокого ранга из числа участников (запасных) без согласия остальных капитанов — при условии, что после замены остаётся 3 и более неиспользованных очка (сумма стоимости всех 5 игроков ≤ 40). В этом случае капитан обязан лишь уведомить организатора и остальных капитанов о произведённой замене.
- 5.5. Особый случай — замена игроком более высокого ранга «со стороны»: если замена производится игроком, отсутствующим в списке участников (запасных), и после определения его ранга организатором и капитанами он оказывается выше по рангу, чем заменяемый игрок, — такая замена допускается только с согласия организатора и всех капитанов команд. Во всех остальных случаях подобные замены запрещены.

### 7. Исключение игрока из команды
Игрок не может быть исключён из состава исключительно по причине личного конфликта, разногласий либо желания капитана заменить его на более сильного участника.
Исключение допускается только при наличии подтверждённого ненадлежащего поведения, включая:
- оскорбления;
- намеренный саботаж;
- отказ играть;
- сознательное ухудшение командной игры;
- иные серьёзные нарушения регламента.
Для исключения игрока должны одновременно выполняться следующие условия:
- имеются доказательства ненадлежащего поведения;
- капитан команды поддерживает исключение;
- остальные игроки команды поддерживают решение;
- необходимое большинство капитанов турнира подтверждает, что поведение игрока является достаточным основанием для замены (для турнира из 8 команд таким большинством являются 6 из 8 капитанов; при другом количестве команд порог определяется организатором по принципу квалифицированного большинства).
После утверждения исключения организатор вправе разрешить замену игрока при соблюдении остальных правил настоящего регламента.

## 6 и 8. Поведение и игровые правила
### 6. Поведение и обязательства игроков
Регистрируясь на турнир, игрок автоматически соглашается с тем, что:
- капитан имеет право выбрать его в любую команду;
- после окончания драфта игрок обязан играть именно за ту команду, которая его выбрала;
- личные симпатии или антипатии к составу команды не являются основанием для отказа от участия;
- каждый игрок обязан добросовестно играть на победу и помогать своей команде.
Если после драфта игрок отказывается играть исключительно потому, что ему не понравилась команда, капитан, отдельные игроки или предполагаемый уровень состава, такой отказ считается нарушением обязательств участника и может повлечь бан на последующие турниры ACE.
При наличии объективной уважительной причины игрок обязан как можно раньше уведомить капитана своей команды и организатора турнира — в этом случае бан не применяется.

### 8.1–8.5. Спортивное поведение, Bro Lane и фиксация ролей
- Все участники обязаны играть исключительно на победу. Намеренный слив игры, саботаж, умышленное бездействие и токсичное поведение запрещены.
- Использование Bro Lane запрещено. Под Bro Lane понимается нестандартное распределение игроков по линиям или стартовым позициям с целью получения преимущества в начале игры. В спорных случаях решение принимает организатор.
- Перед началом драфта каждый участник должен занимать свою игровую позицию в турнирном лобби: Top / Jungle / Mid / ADC / Support. С момента начала драфта чемпионов и до завершения игры обмен ролями между игроками запрещён.

### 8.6–8.9. Технические паузы и перерывы между матчами
- Каждой команде предоставляется собственный лимит технической паузы — не более 15 минут суммарно на одну игру. После исчерпания лимита продолжение паузы возможно только при явном согласии соперника в общем игровом чате /all.
- В сериях Bo3 после завершения каждой карты (кроме последней) командам предоставляется фиксированный перерыв 15 минут. Неготовность к драфту следующей карты без разрешения организатора может повлечь техническое поражение в карте.
- Команда обязана быть готова начать следующий матч по сетке не позднее чем через 30 минут после того, как обе будущих соперничающих команды завершили предыдущий матч и подтвердили результат скриншотом победы.

## 9–11. Опоздания, споры и фиксация рангов
### 9. Опоздание на матч
Команда обязана начать матч в течение 30 минут после того, как обе команды доиграли предыдущую игру и готовы начать новую. Если одна из команд не может начать игру вовремя, соперники вправе согласиться подождать дольше. Если согласия нет — организатор принимает решение о техническом поражении опоздавшей команды.

### 10. Решение спорных ситуаций
Во всех спорных ситуациях окончательное решение принимает организатор турнира. Решение организатора является окончательным.

### 11. Подтверждение и фиксация рангов участников
- 11.1. Ознакомление с рангами: до начала драфта организатор публикует полный список зарегистрированных игроков с указанными рангами. Каждый участник обязан самостоятельно ознакомиться со своим рангом и при желании — с рангами других участников.
- 11.2. Обжалование ранга: если участник считает, что его ранг или ранг другого участника существенно не соответствует реальному уровню игры, он вправе сообщить об этом организатору до начала драфта. После начала драфта претензии по рангам не принимаются.
- 11.3. Комиссия по определению рангов: за день до драфта для рассмотрения спорных случаев формируется комиссия из капитанов команд, учитывающая текущий и прошлые ранги, пиковый рейтинг, сервер, количество матчей, неактивность, статистику, основную роль и соревновательный опыт.
- 11.4. Фиксация рангов: с момента начала драфта рейтинги и стоимость всех участников считаются окончательно утверждёнными и не подлежат изменению.

### Заключительные положения
Все организационные сообщения, инструкции в Discord и решения организатора являются дополнением к настоящему регламенту. При расхождении приоритет имеет последняя опубликованная организатором редакция регламента.
Нарушение любого из требований регламента может повлечь предупреждение, замену игрока, техническое поражение, исключение из турнира либо запрет на участие в последующих турнирах ACE.

## Как проходит турнир (этапы)

Турнир проходит последовательно в 7 этапов:

1. **Регистрация:** игроки подают заявки, выбирают готовность быть капитаном и при желании заранее подтверждают явку.
2. **Check-in:** организатор открывает окно подтверждения явки. После закрытия все неподтверждённые заявки переносятся в резерв (Standby) и не попадают в основной пул драфта.
3. **Настройка драфта:** организатор задаёт число команд (4 / 8 / 12 / 16), режим драфта (бюджетный или свободный), стоимость рангов и утверждает капитанов.
4. **Проверка рангов и жеребьёвка:** фиксируются тиры и стоимость капитанов. При совпадении веса или тира капитаны бросают кубик для определения очерёдности пиков.
5. **Готовность капитанов:** все капитаны подтверждают готовность перед стартом live-драфта.
6. **Live-драфт и роли:** капитаны по очереди выбирают игроков из подтверждённого пула и распределяют роли в командах.
7. **Сетка и матчи:** формируется турнирная сетка, для каждого матча открывается комната драфта чемпионов и фиксируются результаты.`

export const DEFAULT_ACE_RULES_EN = `## 0. Registration & Check-in
By submitting a registration for the tournament, you automatically confirm that you have read, understood, and fully agree to abide by all provisions of this rulebook. Ignorance of the rules does not exempt participants from accountability.

### 0.1. Account Requirements
A participant's primary League of Legends account must be at least Level 60 on either the RU or EUW server. Players must register with their primary gaming accounts.
Using smurf accounts, third-party accounts, account sharing, or letting another person play on a registered account is strictly prohibited.

### 0.2. Draft Rating Evaluation Criteria
When reviewing your application, your tournament rating may be adjusted upward or downward based on:
- overall competitive experience;
- current ranked tier;
- server where the rank was achieved (RU, EUW, EUNE, TR, KR, TW, etc.);
- extended periods of inactivity;
- account statistics, including OP.GG and similar analytics platforms;
- ratio between current and peak rank;
- total ranked games played;
- primary role;
- statistical performance and actual skill level;
- previous tournament results;
- feedback from team captains;
- the player's own reasoned self-assessment;
- any other objective factors affecting skill evaluation.
A formal solo-queue rank alone does not guarantee an identical tournament rating.

### 0.3. Tournament Bracket & Pool Size
The number of formed teams depends on total confirmed registrations (typically 48 to 84+ players):
- 8 teams: 40 main players + up to 8 substitutes (up to 48 total).
- 10 teams: 50 main players + up to 10 substitutes (up to 60 total).
- 12 teams: 60 main players + up to 12 substitutes (up to 72 total).
- 14 teams: 70 main players + up to 14 substitutes (up to 84 total).

### 0.4. Check-in
Check-in confirms your readiness to compete once ELO ratings have been evaluated. Participants must confirm check-in on the website or in the designated tournament channel before the check-in window closes.

## 1–2. Format, Rank Costs & Lobby
### 1.1. Organizer Authority
The tournament organizer reserves the right to resolve any disputed situations not explicitly covered by this rulebook.

### 1.2. Tournament Format
The tournament is played in a 5v5 Double Elimination format:
- Upper Bracket (Winners): all teams start here; losing a first match drops a team to the Lower Bracket while keeping one life.
- Lower Bracket (Losers): teams eliminated from the Upper Bracket compete here; any loss results in immediate elimination.

### 1.3. Discord Presence
Every participant must remain in the official ACE Discord server from the moment of registration until the conclusion of the tournament.

### 1.4. Game Mode & Draft Method
Matches are played on Summoner's Rift. The team draft takes place either on the website or directly inside the League of Legends client using the Tournament Draft lobby mode.

### 1.5. Roster Size & Captain Budget
Each team consists of 5 players, including the captain. Every captain receives the configured salary cap budget (default 43 points) to draft their full 5-player roster, including themselves.

### 1.6. Player Point Costs by Rank
Player costs are determined by the rating assigned during pre-draft evaluation (24 hours before the draft):
| Rank | Cost (pts) |
| Challenger | 18 |
| Grandmaster | 14 |
| Master | 9 |
| Diamond | 7 |
| Emerald | 3 |
| Platinum | 2 |
| Gold | 1 |
Individual player costs may be adjusted based on the criteria in Section 0.2. Master, Grandmaster, and Challenger players are evaluated individually.

### 2.1–2.3. Series Format, Lobby & Broadcast Delay
All matches prior to the Grand Final are Best-of-1 (Bo1). The Grand Final is Best-of-3 (Bo3) Fearless Draft conducted via the website.
Lobby type must be Tournament Draft (Blind/Draft Pick is allowed if champion draft was completed on the website). Spectators are permitted solely for approved Twitch.tv casters with a mandatory 3-minute (180-second) stream delay in OBS (Settings → Advanced → Stream Delay → Enable → 180s).

### 2.4–2.7. Between-Game Substitutions, Side Selection & Voice
- Substitutions are allowed only between matches (or between maps in a Bo3 series), never during champion select or an active game.
- Side selection is decided via coin flip or roll d100 bot; the winner chooses side first.
- During matches, all team members must stay in their designated ACE Discord team voice channel.

## 3–4. Draft Rules & Salary Cap
### 3.1–3.4. Draft Execution & Roster Lock
- The draft takes place at the scheduled time. If a captain notifies the organizer in advance of an absence, a replacement captain is appointed; unexcused absence allows the organizer to replace the captain immediately.
- Once drafted, a player is locked to that roster. Player trades between teams are prohibited.

### 3.5. Draft Pick Order by Round
Pick order is determined by the captains' approved ratings from lowest to highest in Round 1:
- Round 1: 1 ➔ 2 ➔ 3 ➔ 4 ➔ 5 ➔ 6 ➔ 7 ➔ 8
- Round 2: 5 ➔ 6 ➔ 7 ➔ 8 ➔ 1 ➔ 2 ➔ 3 ➔ 4
- Round 3: 4 ➔ 3 ➔ 2 ➔ 1 ➔ 8 ➔ 7 ➔ 6 ➔ 5
- Round 4: 8 ➔ 7 ➔ 6 ➔ 5 ➔ 4 ➔ 3 ➔ 2 ➔ 1*
*Pick order may be adjusted by the organizer depending on total team count.

### 4. Captain Budget Constraint
Throughout the draft, captains must manage their budget so they can always afford to complete a full 5-player roster from the remaining free-agent pool.
Example: with 10 points left and 2 slots open, a captain cannot pick a Master player (9 pts) leaving 1 point if no 1-point players remain in the pool. Any invalid pick that mathematically locks a team out of completing its roster will be reverted by the organizer.

## 5 & 7. Substitutions & Player Removal
### 5. Player Substitution Rules
Substitutions are permitted only if a player is unable to participate or continue:
- 5.1. If a substitute of the required role and identical approved rank is available in the tournament substitute pool, the captain must use that player.
- 5.2. External substitutes may only be brought in if no matching role/rank substitute exists in the pool.
- 5.3. External substitutes are rated by the organizer and captain council, must fit within the team's point cap, and require prior notice to all captains.
- 5.4. If no matching substitute exists in the pool, a team may pick a higher-rated pool substitute without captain vote provided at least 3 unused points remain (total 5-player cost ≤ 40 pts), notifying the organizer and captains.
- 5.5. Bringing in a higher-rated external substitute requires unanimous approval from the organizer and all team captains.

### 7. Removing a Player from a Team
A player cannot be removed due to personal disagreements or a captain's desire to upgrade the roster. Removal is allowed only for verified misconduct (insults, intentional sabotage, refusal to play, griefing, or major rule violations) when supported by evidence, the team captain, the rest of the roster, and a qualified majority of tournament captains (6 of 8 captains in an 8-team bracket).

## 6 & 8. Conduct & In-Game Rules
### 6. Player Conduct & Commitment
By registering, a player agrees to play for whichever captain drafts them. Refusing to play after the draft because of dissatisfaction with teammates, captain, or roster strength violates tournament obligations and may result in a ban from future ACE events. Valid emergencies reported promptly to the captain and organizer are exempt from penalties.

### 8.1–8.5. Sportsmanship, Bro Lane & Role Lock
- All players must compete to win. Intentional feeding, sabotage, AFK behavior, and toxicity are prohibited.
- Bro Lane (unconventional early lane assignments or starting positions designed to gain an unfair early-game advantage) is strictly forbidden.
- Players must occupy their assigned lobby slots (Top / Jungle / Mid / ADC / Support) before champion draft starts; role swapping after draft begins is prohibited.

### 8.6–8.9. Technical Pauses & Match Intervals
- Each team has a total technical pause allowance of 15 minutes per game. Extending beyond 15 minutes requires explicit opponent consent in /all chat.
- In Bo3 series, teams receive a fixed 15-minute break between maps.
- Teams must be ready to start their next bracket match within 30 minutes after both future opponents finish their previous matches and submit victory screenshots.

## 9–11. Tardiness, Disputes & Rank Lock
### 9. Match Tardiness
A team must start its match within 30 minutes once both teams have finished their prior games. If an opponent declines to wait longer, the organizer may award a forfeit win.

### 10. Dispute Resolution
In all disputed matters, the tournament organizer makes the final and binding decision.

### 11. Rank Confirmation & Lock
- 11.1–11.2. The organizer publishes all rated players before the draft. Rank appeals must be submitted prior to the draft; no rank disputes are accepted once drafting begins.
- 11.3. A captain commission reviews borderline ratings one day before the draft using current/peak rank, server, games played, inactivity, stats, main role, and competitive history.
- 11.4. Once the draft starts, all player ratings and point costs are permanently locked. Violation of these rules may result in a warning, forced substitution, map/match forfeit, disqualification, or ban from future ACE tournaments.

## Tournament Flow (Stages)

Every tournament moves sequentially through 7 stages:

1. **Registration:** players submit entries, toggle captain willingness, and may confirm early check-in.
2. **Check-in:** the organizer opens the confirmation window. Once closed, any unconfirmed entries move to Standby and are excluded from the main draft pool.
3. **Draft Setup:** the organizer chooses team count (4 / 8 / 12 / 16), draft mode (budget or free), rank costs, and confirms captains.
4. **Rank Check & Rolls:** captain tiers and prices are locked. Tied captains roll dice to settle pick order.
5. **Ready Check:** all captains confirm readiness before the live draft begins.
6. **Live Draft & Roles:** captains take turns drafting from the confirmed pool and assigning team roles.
7. **Bracket & Matches:** the tournament bracket is generated, Champion Drafter rooms open per match, and results are recorded.`

export function parseRulesIntoChapters(rawText: string): RuleChapter[] {
  const normalized = (rawText || '').replace(/\r\n/g, '\n').trim()
  if (!normalized) return []

  const blocks = normalized.split(/\n(?=##\s+)/)
  const chapters: RuleChapter[] = []

  blocks.forEach((block, idx) => {
    const trimmed = block.trim()
    if (!trimmed) return

    if (trimmed.startsWith('## ')) {
      const newlineIdx = trimmed.indexOf('\n')
      if (newlineIdx === -1) {
        chapters.push({
          index: idx,
          title: trimmed.replace(/^##\s+/, '').trim(),
          body: '',
        })
      } else {
        chapters.push({
          index: idx,
          title: trimmed.slice(3, newlineIdx).trim(),
          body: trimmed.slice(newlineIdx + 1).trim(),
        })
      }
    } else {
      chapters.push({
        index: idx,
        title: `Раздел ${idx + 1}`,
        body: trimmed,
      })
    }
  })

  return chapters
}

export function resolveTournamentRules(
  rules: TournamentRulesMap | null | undefined,
  preferredLang: 'ru' | 'en',
): {
  text: string
  resolvedLang: 'ru' | 'en'
  isFallbackLang: boolean
  isDefaultPreset: boolean
} {
  const ruCustom = (rules?.ru || '').trim()
  const enCustom = (rules?.en || '').trim()

  if (ruCustom || enCustom) {
    if (preferredLang === 'en') {
      if (enCustom) {
        return { text: enCustom, resolvedLang: 'en', isFallbackLang: false, isDefaultPreset: false }
      }
      return { text: ruCustom, resolvedLang: 'ru', isFallbackLang: true, isDefaultPreset: false }
    } else {
      if (ruCustom) {
        return { text: ruCustom, resolvedLang: 'ru', isFallbackLang: false, isDefaultPreset: false }
      }
      return { text: enCustom, resolvedLang: 'en', isFallbackLang: true, isDefaultPreset: false }
    }
  }

  return {
    text: preferredLang === 'en' ? DEFAULT_ACE_RULES_EN : DEFAULT_ACE_RULES_RU,
    resolvedLang: preferredLang,
    isFallbackLang: false,
    isDefaultPreset: true,
  }
}
