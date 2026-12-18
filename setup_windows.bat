@echo off
chcp 65001 >nul
REM ===== ติดตั้ง parcel2 บน Windows: คัดลอกไฟล์ที่ใช้ร่วมจากระบบ parcel เดิม =====
set "OLD=%~dp0..\parcel"
set "NEW=%~dp0"
if not exist "%OLD%\index.php" (
  echo ไม่พบโฟลเดอร์ระบบเดิม %OLD%
  pause
  exit /b 1
)
echo คัดลอก vendor (ชุดสร้างเอกสาร Word)...
xcopy "%OLD%\vendor" "%NEW%vendor\" /E /I /Y /Q >nul
echo คัดลอกแม่แบบเอกสาร...
xcopy "%OLD%\templates\*.docx" "%NEW%templates\" /Y /Q >nul
echo คัดลอกไฟล์ที่อัปโหลดไว้...
for %%D in (committee_orders committee_reports asset_images inspection_photos inspection_reports tracking_reports) do if exist "%OLD%\uploads\%%D" xcopy "%OLD%\uploads\%%D" "%NEW%uploads\%%D\" /E /I /Y /Q >nul
echo.
echo เสร็จแล้ว เปิด http://localhost/parcel2/
pause
