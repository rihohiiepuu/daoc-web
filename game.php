<?php
// src/GameServer/gameobjects/GamePlayer.cs, REALMPOINTS_FOR_LEVEL
const THRESHOLDS = [
    0, 0, 25, 125, 350, 750, 1375, 2275, 3500, 5100,
    7125, 9625, 12650, 16250, 20475, 25375, 31000, 37400, 44625, 52725,
    61750, 71750, 82775, 94875, 108100, 122500, 138125, 155025, 173250, 192850,
    213875, 236375, 260400, 286000, 313225, 342125, 372750, 405150, 439375, 475475,
    513500, 553500, 595525, 639625, 685850, 734250, 784875, 837775, 893000, 950600,
    1010625, 1073125, 1138150, 1205750, 1275975, 1348875, 1424500, 1502900, 1584125, 1668225,
    1755250, 1845250, 1938275, 2034375, 2133600, 2236000, 2341625, 2450525, 2562750, 2678350,
    2797375, 2919875, 3045900, 3175500, 3308725, 3445625, 3586250, 3730650, 3878875, 4030975,
    4187000, 4347000, 4511025, 4679125, 4851350, 5027750, 5208375, 5393275, 5582500, 5776100,
    5974125, 6176625, 6383650, 6595250, 6811475, 7032375, 7258000, 7488400, 7723625, 7963725,
    8208750, 9111713, 10114001, 11226541, 12461460, 13832221, 15353765, 17042680, 18917374, 20998286,
    23308097, 25871988, 28717906, 31876876, 35383333, 39275499, 43595804, 48391343, 53714390, 59622973,
    66181501, 73461466, 81542227, 90511872, 100468178, 111519678, 123786843, 137403395, 152517769, 169294723,
    187917143,
];

// src/GameServer/Enums/eCharacterClass.cs
const CLASSES = [
    0 => 'Unknown',
    1 => 'Paladin',
    2 => 'Armsman',
    3 => 'Scout',
    4 => 'Minstrel',
    5 => 'Theurgist',
    6 => 'Cleric',
    7 => 'Wizard',
    8 => 'Sorcerer',
    9 => 'Infiltrator',
    10 => 'Friar',
    11 => 'Mercenary',
    12 => 'Necromancer',
    13 => 'Cabalist',
    14 => 'Fighter',
    15 => 'Elementalist',
    16 => 'Acolyte',
    17 => 'AlbionRogue',
    18 => 'Mage',
    19 => 'Reaver',
    20 => 'Disciple',
    21 => 'Thane',
    22 => 'Warrior',
    23 => 'Shadowblade',
    24 => 'Skald',
    25 => 'Hunter',
    26 => 'Healer',
    27 => 'Spiritmaster',
    28 => 'Shaman',
    29 => 'Runemaster',
    30 => 'Bonedancer',
    31 => 'Berserker',
    32 => 'Savage',
    33 => 'Heretic',
    34 => 'Valkyrie',
    35 => 'Viking',
    36 => 'Mystic',
    37 => 'Seer',
    38 => 'MidgardRogue',
    39 => 'Bainshee',
    40 => 'Eldritch',
    41 => 'Enchanter',
    42 => 'Mentalist',
    43 => 'Blademaster',
    44 => 'Hero',
    45 => 'Champion',
    46 => 'Warden',
    47 => 'Druid',
    48 => 'Bard',
    49 => 'Nightshade',
    50 => 'Ranger',
    51 => 'Magician',
    52 => 'Guardian',
    53 => 'Naturalist',
    54 => 'Stalker',
    55 => 'Animist',
    56 => 'Valewalker',
    57 => 'Forester',
    58 => 'Vampiir',
    59 => 'Warlock',
    60 => 'MaulerAlb',
    61 => 'MaulerMid',
    62 => 'MaulerHib',
    63 => 'Sluaghbinder',
];

const REALMS = ['Neutral', 'Albion', 'Midgard', 'Hibernia'];
// src/GameServer/gameutils/IGameInventory.cs, eInventorySlot
const SLOTS = [
    7=>'Horse armor', 8=>'Barding', 9=>'Horse', 10=>'Right hand', 11=>'Left hand',
    12=>'Two-handed', 13=>'Ranged', 14=>'Quiver 1', 15=>'Quiver 2', 16=>'Quiver 3',
    17=>'Quiver 4', 21=>'Head', 22=>'Hands', 23=>'Feet', 24=>'Jewel', 25=>'Chest',
    26=>'Cloak', 27=>'Legs', 28=>'Arms', 29=>'Neck', 32=>'Waist', 33=>'Left bracer',
    34=>'Right bracer', 35=>'Left ring', 36=>'Right ring', 37=>'Mythical',
];

function rankLabel(int $points, ?int $level = null): string {
    if (!$level && $points > 0) {
        // AutonomousBotRealmPointRewards.RealmLevelFor
        for ($level = count(THRESHOLDS)-1; $level > 0; --$level) {
            if ($points >= THRESHOLDS[$level]) break;
        }
    }
    return sprintf('RR%dL%d', 1 + intdiv($level ?? 0, 10), ($level ?? 0) % 10);
}

function botStatus(array $bot): string {
    if (filter_var($bot['IsRetired'], FILTER_VALIDATE_BOOLEAN)) return 'Retired';
    if (!filter_var($bot['IsOnline'], FILTER_VALIDATE_BOOLEAN)) return 'Offline';
    return filter_var($bot['IsAlive'], FILTER_VALIDATE_BOOLEAN) ? 'Online' : 'Dead';
}

function inventory(SQLite3 $db, int $id): array {
    $query = $db->prepare(<<<'SQL'
        SELECT i.SlotPosition, i.Count, i.Condition,
               coalesce(u.Name, t.Name, nullif(i.UTemplate_Id,''), i.ITemplate_Id) AS Item,
               coalesce(u.Level, t.Level) AS Level, coalesce(u.Quality, t.Quality) AS Quality
        FROM Inventory i
        LEFT JOIN ItemUnique u ON u.Id_nb = nullif(i.UTemplate_Id,'')
        LEFT JOIN ItemTemplate t ON t.Id_nb = i.ITemplate_Id
        WHERE i.OwnerID = :owner AND i.OwnerLot = 0 ORDER BY i.SlotPosition
        SQL);
    $query->bindValue(':owner', "offlinebot:$id", SQLITE3_TEXT);
    $result = $query->execute();
    $bags = ['Equipped'=>[], 'Backpack'=>[], 'Other storage'=>[]];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $slot = (int)$row['SlotPosition'];
        $pack = $slot >= 40 && $slot <= 79;
        $group = isset(SLOTS[$slot]) ? 'Equipped' : ($pack ? 'Backpack' : 'Other storage');
        $bags[$group][] = [SLOTS[$slot] ?? ($pack ? $slot-39 : $slot), $row['Item'],
            $row['Count'], $row['Level'], $row['Quality'], $row['Condition']];
    }
    return $bags;
}
