<?php
/**
 * ตั้งค่าระบบ (ไฟล์นี้ถูกป้องกันไม่ให้เปิดผ่านเว็บ)
 *
 * แนะนำ: อย่าใส่รหัสผ่านจริงในไฟล์นี้ ให้คัดลอก config.local.sample.php เป็น config.local.php
 * แล้วใส่เฉพาะค่าที่ต่างจากค่าเริ่มต้น (เช่น Neon Connection string) — config.local.php จะไม่ถูกนำขึ้น git
 */
return [
    // เลือกฐานข้อมูล: 'mysql' = MySQL/MariaDB บน XAMPP, 'pgsql' = Neon (PostgreSQL)
    // (ตั้งผ่าน environment variable DB_DRIVER ได้เช่นกัน)
    // ว่าง = อัตโนมัติ (มี DATABASE_URL หรือ url ของ Neon → ใช้ Neon, ไม่มี → ใช้ MySQL)
    'driver' => '',

    // ฐานข้อมูล MySQL (XAMPP) — ใช้ฐานข้อมูลเดิมของระบบ parcel
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'asset_management_db',
        'user' => 'root',
        'pass' => '',
    ],

    // ฐานข้อมูล Neon (PostgreSQL)
    // วิธีง่ายสุด: คัดลอก Connection string จากหน้า Neon Console มาวางที่ 'url'
    // เช่น postgresql://user:password@ep-xxxx.ap-southeast-1.aws.neon.tech/neondb?sslmode=require
    // (หรือตั้ง environment variable DATABASE_URL แทนก็ได้ ปลอดภัยกว่าเขียนในไฟล์)
    'pgsql' => [
        'url'     => '',
        // หรือกรอกแยกช่อง ถ้าไม่ใช้ url
        'host'    => '',
        'port'    => 5432,
        'name'    => 'neondb',
        'user'    => '',
        'pass'    => '',
        'sslmode' => 'require',
    ],

    // ปล่อยว่าง = ระบบหาเองอัตโนมัติ (เช่น /parcel2)
    'base_url' => '',

    // ออกจากระบบอัตโนมัติเมื่อไม่ได้ใช้งาน (นาที)
    'session_idle_minutes' => 30,

    // ล็อกการเข้าสู่ระบบเมื่อใส่รหัสผิดเกินกำหนด
    'login_max_attempts' => 5,
    'login_lock_minutes' => 15,

    // ตรวจสอบใบรับรอง SSL เวลาส่งข้อความ Telegram (ถ้าส่งไม่ออกบน XAMPP ให้ลองตั้งเป็น false)
    'telegram_ssl_verify' => true,

    // true = แสดงรายละเอียดข้อผิดพลาดบนหน้าจอ (ใช้ตอนพัฒนาเท่านั้น)
    'debug' => false,
];
