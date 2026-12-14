-- Manual and idempotent. Safe to run again: it creates only what is missing and never
-- overwrites rooms edited from the screen.
--
-- Weekly timetables, phase 1: university buildings and rooms, plus the role
-- "مدير الشؤون الإدارية" (under the administrative vice president) that manages them.
-- A super admin assigns the role from the accounts screen.
USE `alrowad_uni_rust`;

CREATE TABLE IF NOT EXISTS `alrowad_uni_rust`.`university_buildings` (
    building_id INT NOT NULL AUTO_INCREMENT,
    building_code VARCHAR(30) NOT NULL,
    building_name VARCHAR(150) NOT NULL,
    description VARCHAR(255) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (building_id),
    UNIQUE KEY uq_university_buildings_code (building_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- room_number is per building and room type: قاعة 1, مدرج 1, مخبر 1 ...
-- available_days: ISO weekdays (1 = Monday ... 7 = Sunday), comma separated; NULL = all university days.
CREATE TABLE IF NOT EXISTS `alrowad_uni_rust`.`university_rooms` (
    room_id INT NOT NULL AUTO_INCREMENT,
    building_id INT NOT NULL,
    room_type VARCHAR(16) NOT NULL,
    room_number INT NOT NULL,
    room_name VARCHAR(100) NULL,
    floor_number TINYINT NULL,
    capacity INT NULL,
    equipment VARCHAR(255) NULL,
    college_id INT NULL,
    available_days VARCHAR(20) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (room_id),
    UNIQUE KEY uq_university_rooms_number (building_id, room_type, room_number),
    CONSTRAINT fk_university_rooms_building FOREIGN KEY (building_id) REFERENCES `alrowad_uni_rust`.`university_buildings` (building_id),
    CONSTRAINT fk_university_rooms_college FOREIGN KEY (college_id) REFERENCES `alrowad_uni_rust`.`colleges` (college_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `alrowad_uni_rust`.`university_buildings` (building_code, building_name, description)
SELECT b.code, b.name, b.description
FROM (
    SELECT 'MAIN' AS code, 'المبنى الرئيسي' AS name, 'رئاسة الجامعة وكليات الهندسة والتربية ومعهد التنمية المجتمعية' AS description
    UNION ALL SELECT 'SECOND', 'المبنى الثاني', 'كلية العلوم الإدارية والمالية وكلية الحقوق ومعهد العلوم الإدارية والمالية'
    UNION ALL SELECT 'SPORTS', 'مبنى الصالة الرياضية', 'كلية التربية البدنية والرياضية - طريق المعبار'
) b
WHERE NOT EXISTS (SELECT 1 FROM `alrowad_uni_rust`.`university_buildings` existing WHERE existing.building_code = b.code);

-- Main building as reported: floors 1 and 2 have one amphitheater and four halls each,
-- floor 3 the labs. Capacities are filled from the screen. Rooms of floor 4 and of the
-- other buildings are added from the screen once their numbers are known.
INSERT INTO `alrowad_uni_rust`.`university_rooms` (building_id, room_type, room_number, room_name, floor_number, equipment, status)
SELECT building.building_id, r.room_type, r.room_number, r.room_name, r.floor_number, r.equipment, r.status
FROM (
    SELECT 'hall' AS room_type, 1 AS room_number, NULL AS room_name, 1 AS floor_number, 'شاشة عرض أو بروجكتر' AS equipment, 'active' AS status
    UNION ALL SELECT 'hall', 2, NULL, 1, 'شاشة عرض أو بروجكتر', 'active'
    UNION ALL SELECT 'hall', 3, NULL, 1, 'شاشة عرض أو بروجكتر', 'active'
    UNION ALL SELECT 'hall', 4, NULL, 1, 'شاشة عرض أو بروجكتر', 'active'
    UNION ALL SELECT 'hall', 5, NULL, 2, 'شاشة عرض أو بروجكتر', 'active'
    UNION ALL SELECT 'hall', 6, NULL, 2, 'شاشة عرض أو بروجكتر', 'active'
    UNION ALL SELECT 'hall', 7, NULL, 2, 'شاشة عرض أو بروجكتر', 'active'
    UNION ALL SELECT 'hall', 8, NULL, 2, 'شاشة عرض أو بروجكتر', 'active'
    UNION ALL SELECT 'amphitheater', 1, NULL, 1, 'شاشتا عرض', 'active'
    UNION ALL SELECT 'amphitheater', 2, NULL, 2, 'شاشتا عرض', 'active'
    UNION ALL SELECT 'lab', 1, 'مخبر الحاسوب', 3, 'مجهز بالكامل', 'active'
    UNION ALL SELECT 'lab', 2, 'مخبر الفيزياء', 3, 'مجهز بالكامل', 'active'
    UNION ALL SELECT 'lab', 3, 'مخبر الكيمياء', 3, NULL, 'active'
    UNION ALL SELECT 'lab', 4, 'مخبر اللغات', 3, 'مجهز بالكامل', 'active'
    UNION ALL SELECT 'lab', 5, 'مخبر الرسم الهندسي', 3, 'مجهز بالكامل', 'active'
    UNION ALL SELECT 'lab', 6, 'مخبر حفظ العينات', 3, NULL, 'active'
    UNION ALL SELECT 'lab', 7, 'مخبر الكهرباء', 3, NULL, 'needs_equipment'
) r
JOIN `alrowad_uni_rust`.`university_buildings` building ON building.building_code = 'MAIN'
WHERE NOT EXISTS (SELECT 1 FROM `alrowad_uni_rust`.`university_rooms` existing WHERE existing.building_id = building.building_id);

INSERT INTO `alrowad_uni_rust`.`system_modules` (module_code, module_name, description, is_active, created_at, updated_at)
SELECT 'timetable', 'جداول الدوام', 'القاعات وجداول المحاضرات الأسبوعية', 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM `alrowad_uni_rust`.`system_modules` WHERE module_code = 'timetable');

INSERT INTO `alrowad_uni_rust`.`permissions` (module_id, permission_code, permission_name, description, is_active, created_at, updated_at)
SELECT m.module_id, 'timetable.manage', 'إدارة القاعات وجداول الدوام',
       'تسجيل القاعات والمخابر وجدول المحاضرات', 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
FROM `alrowad_uni_rust`.`system_modules` m
WHERE m.module_code = 'timetable'
  AND NOT EXISTS (SELECT 1 FROM `alrowad_uni_rust`.`permissions` p WHERE p.permission_code = 'timetable.manage');

INSERT INTO `alrowad_uni_rust`.`roles` (role_code, role_name, description, is_system_role, is_active, created_at, updated_at)
SELECT 'administrative_affairs_director', 'مدير الشؤون الإدارية',
       'يلي نائب رئيس الجامعة للشؤون الإدارية. يسجل القاعات وجدول الدوام. يسنده مدير النظام من شاشة الحسابات.',
       1, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM `alrowad_uni_rust`.`roles` WHERE role_code = 'administrative_affairs_director');

INSERT INTO `alrowad_uni_rust`.`role_permissions` (role_id, permission_id, granted_at)
SELECT r.role_id, p.permission_id, CURRENT_TIMESTAMP
FROM `alrowad_uni_rust`.`roles` r
JOIN `alrowad_uni_rust`.`permissions` p ON p.permission_code = 'timetable.manage'
WHERE r.role_code = 'administrative_affairs_director'
  AND NOT EXISTS (
      SELECT 1 FROM `alrowad_uni_rust`.`role_permissions` existing
      WHERE existing.role_id = r.role_id AND existing.permission_id = p.permission_id
  );

-- Verify: expect 3 buildings, 17 main-building rooms (8 halls, 2 amphitheaters, 7 labs),
-- and the role holding the permission.
SELECT
    (SELECT COUNT(*) FROM `alrowad_uni_rust`.`university_buildings`) AS buildings,
    (SELECT COUNT(*) FROM `alrowad_uni_rust`.`university_rooms` rm JOIN `alrowad_uni_rust`.`university_buildings` b ON b.building_id = rm.building_id WHERE b.building_code = 'MAIN') AS main_building_rooms,
    (SELECT COUNT(*) FROM `alrowad_uni_rust`.`role_permissions` rp
        JOIN `alrowad_uni_rust`.`roles` r ON r.role_id = rp.role_id AND r.role_code = 'administrative_affairs_director'
        JOIN `alrowad_uni_rust`.`permissions` p ON p.permission_id = rp.permission_id AND p.permission_code = 'timetable.manage') AS role_has_permission;
