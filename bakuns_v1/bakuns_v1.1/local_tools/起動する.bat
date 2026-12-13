@echo off
chcp 65001 > nul
cd /d "%~dp0"
where node > nul 2>&1
if %errorlevel% neq 0 (
  echo Node.js が見つかりませんでした。公式サイトから Node.js をインストールしてください。
  pause
  exit /b
)
node run_local_llm.mjs
echo.
pause