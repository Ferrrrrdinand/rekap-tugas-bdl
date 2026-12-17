#!/usr/bin/env python3
"""
Google Drive Periodic Folder Checker for BDL Tugas Rekap.

Scans the root Google Drive folder (PENGUMPULAN SELURUH TUGAS), inspects all
Kelompok folders and their weekly Tugas Minggu subfolders, evaluates completion
status, and exports structured results to JSON (data/rekap.json) and Excel
(data/rekap.xlsx).
"""

from __future__ import annotations

import argparse
import json
import os
import re
import sys
import time
from datetime import datetime, timezone, timedelta
from pathlib import Path
from typing import Any

try:
    from dotenv import load_dotenv
except ImportError:  # pragma: no cover
    load_dotenv = None

try:
    import openpyxl
    from openpyxl.styles import Alignment, Border, Font, PatternFill, Side
    from openpyxl.utils import get_column_letter
    HAS_OPENPYXL = True
except ImportError:
    HAS_OPENPYXL = False

BASE_DIR = Path(__file__).resolve().parent.parent
DATA_DIR = BASE_DIR / "data"
DEFAULT_FOLDER_ID = "1UpE5wK7oqFoUahACyeK4oy0WTMeCa-p8"
FOLDER_MIME = "application/vnd.google-apps.folder"
WIB_TZ = timezone(timedelta(hours=7))

CANONICAL_TASKS = [
    "Tugas Minggu 1 : Installasi 4 DBMS",
    "Tugas Minggu 2 : Fungsi Insert Dasar 4 DBMS",
    "Tugas Minggu 3 : Fungsi Aggragate 4 DBMS Dan Group By",
    "Tugas Minggu 4 : 100 Soal dan Kuncinya",
    "Tugas Minggu 5 : Fungsi Bawaan 4 DBMS",
    "Tugas Minggu 6 : Fungsi Custom Dan Subquarry 4 DBMS",
    "Tugas Minggu 7 : Install Virtual Machine, Install MYSQL Dan Postgree Di Masing Masing OS, Terus Hubungkan Semuanya Dengan Database Yang Kita Miliki",
    "Tugas Minggu 8 : Buat Website Aplikasi Yang Dapat Menjalankan Fungsi Database Kalian (PHP NATIVE)",
    "Tugas Minggu 9: Tugas Paper memilih 20 jurnal",
    "Tugas Minggu ke 10: 100 Soal Untuk ETS dari awal materi hingga Subquerry (Dl : 19-10-2026)",
    "Tugas Minggu 11: 2 SubQuery Menampilkan Ranking 1, 2, 3 (tertinggi dan terendah) + contoh dengan insert loop/variasi nilai, kode untuk view tabel (generated min. 1000 data) Dan Stored Procedure",
    "Tugas Minggu 12 : Pengumpulan Trigger After Insert",
    "Tugas Minggu 13 : Masukan PDF hasil dari Subquarry + Stored Procedure + Trigger Insert Update Delete dalam MYSQL",
    "Tugas Minggu 14 : Masukan PDF hasil dari Subquarry + Stored Procedure + Trigger Insert Update Delete dalam Postgre",
    "Tugas Minggu 15 : Masukan PDF hasil dari Subquarry + Stored Procedure + Trigger Insert Update Delete dalam SQL Server",
    "Tugas Minggu 16 : Masukan PDF hasil dari Subquarry + Stored Procedure + Trigger Insert Update Delete dalam Oracle SQL",
]


def natural_key(text: str) -> list[int | str]:
    """Return a sort key that orders embedded numbers numerically."""
    return [int(part) if part.isdigit() else part.lower() for part in re.split(r"(\d+)", text)]


def extract_week_number(task_name: str) -> int | None:
    """Extract the week number from a task folder name like 'Tugas Minggu ke 10: ...'."""
    match = re.search(r"minggu(?:\s+ke)?\s*(\d+)", task_name, re.IGNORECASE)
    return int(match.group(1)) if match else None


def extract_group_number(group_name: str) -> int | None:
    """Extract group number from a folder name like 'Kelompok 12'."""
    match = re.search(r"kelompok\s*(\d+)", group_name, re.IGNORECASE)
    return int(match.group(1)) if match else None


def build_drive_service() -> Any:
    """Build an authenticated Google Drive v3 API service."""
    from googleapiclient.discovery import build

    sa_json_str = os.getenv("GOOGLE_SERVICE_ACCOUNT_JSON", "").strip()
    sa_file = os.getenv("GOOGLE_SERVICE_ACCOUNT_FILE", "service_account.json").strip()
    api_key = os.getenv("GOOGLE_API_KEY", "").strip()

    scopes = ["https://www.googleapis.com/auth/drive.readonly"]

    if sa_json_str:
        from google.oauth2 import service_account
        info = json.loads(sa_json_str)
        creds = service_account.Credentials.from_service_account_info(info, scopes=scopes)
        return build("drive", "v3", credentials=creds, cache_discovery=False)

    sa_path = Path(sa_file)
    if not sa_path.is_absolute():
        sa_path = BASE_DIR / sa_path
    if sa_path.exists():
        from google.oauth2 import service_account
        creds = service_account.Credentials.from_service_account_file(str(sa_path), scopes=scopes)
        return build("drive", "v3", credentials=creds, cache_discovery=False)

    if api_key:
        return build("drive", "v3", developerKey=api_key, cache_discovery=False)

    raise RuntimeError(
        "Kredensial Google Drive tidak ditemukan. Set GOOGLE_SERVICE_ACCOUNT_JSON, "
        "sediakan file service_account.json, atau set GOOGLE_API_KEY di .env."
    )


def list_children(service: Any, folder_id: str) -> list[dict[str, Any]]:
    """List all non-trashed children inside a Google Drive folder with pagination."""
    items: list[dict[str, Any]] = []
    page_token: str | None = None
    query = f"'{folder_id}' in parents and trashed = false"
    fields = "nextPageToken, files(id, name, mimeType, size, modifiedTime, webViewLink)"

    while True:
        resp = (
            service.files()
            .list(
                q=query,
                fields=fields,
                pageSize=1000,
                pageToken=page_token,
                supportsAllDrives=True,
                includeItemsFromAllDrives=True,
            )
            .execute()
        )
        items.extend(resp.get("files", []))
        page_token = resp.get("nextPageToken")
        if not page_token:
            break

    return items


def list_files_recursive(service: Any, folder_id: str, prefix: str = "", depth: int = 0) -> list[dict[str, Any]]:
    """List all non-folder files in a folder, descending into subfolders up to depth 3."""
    results: list[dict[str, Any]] = []
    for item in list_children(service, folder_id):
        name = item.get("name", "")
        display_name = f"{prefix}/{name}" if prefix else name
        if item.get("mimeType") == FOLDER_MIME:
            if depth < 3:
                results.extend(list_files_recursive(service, item["id"], display_name, depth + 1))
        else:
            item_copy = dict(item)
            item_copy["name"] = display_name
            results.append(item_copy)
    return results


def format_size(size_bytes: int | str | None) -> str:
    """Format byte size into human-readable string."""
    if size_bytes is None or size_bytes == "":
        return "-"
    num = int(size_bytes)
    for unit in ("B", "KB", "MB", "GB"):
        if num < 1024:
            return f"{num:.0f} {unit}" if unit == "B" else f"{num:.1f} {unit}"
        num /= 1024
    return f"{num:.1f} TB"


def evaluate_group_status(completed: int, total: int) -> str:
    """Classify group completion status."""
    if total > 0 and completed >= total:
        return "Lengkap"
    if completed > 0:
        return "Sebagian"
    return "Belum"


def scan_drive(folder_id: str, min_files: int = 1) -> dict[str, Any]:
    """Scan Google Drive root folder and return the full structured recap payload."""
    service = build_drive_service()
    root_meta = (
        service.files()
        .get(fileId=folder_id, fields="id, name, webViewLink", supportsAllDrives=True)
        .execute()
    )

    root_children = list_children(service, folder_id)
    group_folders = [c for c in root_children if c.get("mimeType") == FOLDER_MIME]
    group_folders.sort(key=lambda x: natural_key(x.get("name", "")))

    discovered_tasks_by_week: dict[int, str] = {}
    raw_groups: list[dict[str, Any]] = []

    for g_folder in group_folders:
        g_name = g_folder["name"]
        g_id = g_folder["id"]
        sub_children = list_children(service, g_id)
        task_folders = [c for c in sub_children if c.get("mimeType") == FOLDER_MIME]
        task_folders.sort(key=lambda x: natural_key(x.get("name", "")))

        tasks_map: dict[int, dict[str, Any]] = {}
        extra_tasks: list[dict[str, Any]] = []

        for t_folder in task_folders:
            t_name = t_folder["name"]
            t_id = t_folder["id"]
            files = list_files_recursive(service, t_id)
            files.sort(key=lambda x: natural_key(x.get("name", "")))

            formatted_files = [
                {
                    "id": f.get("id"),
                    "name": f.get("name"),
                    "mimeType": f.get("mimeType"),
                    "size": int(f["size"]) if f.get("size") else 0,
                    "sizeHuman": format_size(f.get("size")),
                    "modifiedTime": f.get("modifiedTime"),
                    "webViewLink": f.get("webViewLink"),
                }
                for f in files
            ]

            week_num = extract_week_number(t_name)
            task_entry = {
                "week": week_num,
                "name": t_name,
                "folderId": t_id,
                "webViewLink": t_folder.get("webViewLink") or f"https://drive.google.com/drive/folders/{t_id}",
                "fileCount": len(formatted_files),
                "done": len(formatted_files) >= min_files,
                "files": formatted_files,
            }

            if week_num is not None:
                discovered_tasks_by_week.setdefault(week_num, t_name)
                tasks_map[week_num] = task_entry
            else:
                extra_tasks.append(task_entry)

        raw_groups.append(
            {
                "name": g_name,
                "number": extract_group_number(g_name),
                "folderId": g_id,
                "webViewLink": g_folder.get("webViewLink") or f"https://drive.google.com/drive/folders/{g_id}",
                "tasksMap": tasks_map,
                "extraTasks": extra_tasks,
            }
        )

    # Build canonical task catalog ordered by week number
    if discovered_tasks_by_week:
        week_numbers = sorted(discovered_tasks_by_week.keys())
        task_catalog = [
            {"week": w, "shortLabel": f"M{w}", "name": discovered_tasks_by_week[w]}
            for w in week_numbers
        ]
    else:
        task_catalog = [
            {"week": idx + 1, "shortLabel": f"M{idx + 1}", "name": name}
            for idx, name in enumerate(CANONICAL_TASKS)
        ]

    groups_output: list[dict[str, Any]] = []
    for g in raw_groups:
        ordered_tasks: list[dict[str, Any]] = []
        completed_count = 0
        total_files = 0

        for cat in task_catalog:
            w = cat["week"]
            if w in g["tasksMap"]:
                t = g["tasksMap"][w]
            else:
                t = {
                    "week": w,
                    "name": cat["name"],
                    "folderId": None,
                    "webViewLink": g["webViewLink"],
                    "fileCount": 0,
                    "done": False,
                    "files": [],
                }
            if t["done"]:
                completed_count += 1
            total_files += t["fileCount"]
            ordered_tasks.append(t)

        total_tasks = len(task_catalog)
        pct = round((completed_count / total_tasks) * 100, 1) if total_tasks else 0.0
        groups_output.append(
            {
                "name": g["name"],
                "number": g["number"],
                "folderId": g["folderId"],
                "webViewLink": g["webViewLink"],
                "completedTasks": completed_count,
                "totalTasks": total_tasks,
                "completionPct": pct,
                "totalFiles": total_files,
                "status": evaluate_group_status(completed_count, total_tasks),
                "tasks": ordered_tasks,
            }
        )

    return build_payload(
        folder_id=folder_id,
        folder_name=root_meta.get("name", "PENGUMPULAN SELURUH TUGAS"),
        folder_url=root_meta.get("webViewLink") or f"https://drive.google.com/drive/folders/{folder_id}",
        task_catalog=task_catalog,
        groups=groups_output,
        min_files=min_files,
        is_demo=False,
    )


def build_payload(
    folder_id: str,
    folder_name: str,
    folder_url: str,
    task_catalog: list[dict[str, Any]],
    groups: list[dict[str, Any]],
    min_files: int,
    is_demo: bool,
) -> dict[str, Any]:
    """Assemble the final JSON payload with summary statistics."""
    now_wib = datetime.now(WIB_TZ)
    lengkap = sum(1 for g in groups if g["status"] == "Lengkap")
    sebagian = sum(1 for g in groups if g["status"] == "Sebagian")
    belum = sum(1 for g in groups if g["status"] == "Belum")

    return {
        "meta": {
            "folderId": folder_id,
            "folderName": folder_name,
            "folderUrl": folder_url,
            "lastCheckedIso": now_wib.isoformat(),
            "lastCheckedDisplay": now_wib.strftime("%d %b %Y, %H:%M:%S WIB"),
            "minFilesPerTask": min_files,
            "isDemo": is_demo,
        },
        "summary": {
            "totalGroups": len(groups),
            "totalTasks": len(task_catalog),
            "lengkapCount": lengkap,
            "sebagianCount": sebagian,
            "belumCount": belum,
            "totalFiles": sum(g["totalFiles"] for g in groups),
        },
        "taskCatalog": task_catalog,
        "groups": groups,
    }


def generate_demo_payload(folder_id: str, min_files: int = 1) -> dict[str, Any]:
    """Generate realistic demo data matching the 12 groups and 16 weekly tasks."""
    task_catalog = [
        {"week": idx + 1, "shortLabel": f"M{idx + 1}", "name": name}
        for idx, name in enumerate(CANONICAL_TASKS)
    ]

    # Sample completion patterns across 12 groups
    done_counts = [16, 15, 16, 12, 16, 10, 14, 8, 16, 0, 13, 6]
    groups: list[dict[str, Any]] = []

    for idx, done_target in enumerate(done_counts, start=1):
        tasks: list[dict[str, Any]] = []
        total_files = 0
        for cat in task_catalog:
            w = cat["week"]
            is_done = w <= done_target
            files = []
            if is_done:
                files = [
                    {
                        "id": f"demo-{idx}-{w}",
                        "name": f"BDL_A_KELOMPOK {idx}_T{w}.pdf",
                        "mimeType": "application/pdf",
                        "size": 245760 + (w * 10240),
                        "sizeHuman": format_size(245760 + (w * 10240)),
                        "modifiedTime": "2026-12-10T10:00:00Z",
                        "webViewLink": f"https://drive.google.com/drive/folders/{folder_id}",
                    }
                ]
            total_files += len(files)
            tasks.append(
                {
                    "week": w,
                    "name": cat["name"],
                    "folderId": f"demo-folder-{idx}-{w}",
                    "webViewLink": f"https://drive.google.com/drive/folders/{folder_id}",
                    "fileCount": len(files),
                    "done": is_done,
                    "files": files,
                }
            )

        total_tasks = len(task_catalog)
        groups.append(
            {
                "name": f"Kelompok {idx}",
                "number": idx,
                "folderId": f"demo-group-{idx}",
                "webViewLink": f"https://drive.google.com/drive/folders/{folder_id}",
                "completedTasks": done_target,
                "totalTasks": total_tasks,
                "completionPct": round((done_target / total_tasks) * 100, 1),
                "totalFiles": total_files,
                "status": evaluate_group_status(done_target, total_tasks),
                "tasks": tasks,
            }
        )

    return build_payload(
        folder_id=folder_id,
        folder_name="PENGUMPULAN SELURUH TUGAS",
        folder_url=f"https://drive.google.com/drive/folders/{folder_id}",
        task_catalog=task_catalog,
        groups=groups,
        min_files=min_files,
        is_demo=True,
    )


def export_excel(payload: dict[str, Any], output_path: Path) -> None:
    """Export the recap payload to a styled multi-sheet Excel (.xlsx) workbook."""
    if not HAS_OPENPYXL:
        print("[WARN] openpyxl tidak terpasang, melewati pembuatan rekap.xlsx.", file=sys.stderr)
        return

    wb = openpyxl.Workbook()
    header_fill = PatternFill("solid", fgColor="1E3A8A")
    header_font = Font(bold=True, color="FFFFFF", size=11)
    done_fill = PatternFill("solid", fgColor="DCFCE7")
    done_font = Font(bold=True, color="166534")
    partial_fill = PatternFill("solid", fgColor="FEF9C3")
    partial_font = Font(bold=True, color="854D0E")
    todo_fill = PatternFill("solid", fgColor="FEE2E2")
    todo_font = Font(bold=True, color="991B1B")
    thin_border = Border(
        left=Side(style="thin", color="CBD5E1"),
        right=Side(style="thin", color="CBD5E1"),
        top=Side(style="thin", color="CBD5E1"),
        bottom=Side(style="thin", color="CBD5E1"),
    )

    # Sheet 1: Ringkasan Kelompok
    ws_sum = wb.active
    ws_sum.title = "Ringkasan Kelompok"
    ws_sum.append(["Rekap Pengumpulan Tugas - " + payload["meta"]["folderName"]])
    ws_sum["A1"].font = Font(bold=True, size=14, color="1E3A8A")
    ws_sum.append([f"Terakhir dicek: {payload['meta']['lastCheckedDisplay']}"])
    ws_sum.append([])

    sum_headers = ["No", "Kelompok", "Tugas Selesai", "Total Tugas", "Persentase (%)", "Total File", "Status", "Link Folder"]
    ws_sum.append(sum_headers)
    header_row = 4
    for col_idx in range(1, len(sum_headers) + 1):
        cell = ws_sum.cell(row=header_row, column=col_idx)
        cell.fill = header_fill
        cell.font = header_font
        cell.alignment = Alignment(horizontal="center", vertical="center")
        cell.border = thin_border

    for idx, g in enumerate(payload["groups"], start=1):
        row_idx = header_row + idx
        ws_sum.append(
            [
                idx,
                g["name"],
                g["completedTasks"],
                g["totalTasks"],
                g["completionPct"],
                g["totalFiles"],
                g["status"],
                g["webViewLink"],
            ]
        )
        for col_idx in range(1, len(sum_headers) + 1):
            c = ws_sum.cell(row=row_idx, column=col_idx)
            c.border = thin_border
            if col_idx in (1, 3, 4, 5, 6, 7):
                c.alignment = Alignment(horizontal="center", vertical="center")
        status_cell = ws_sum.cell(row=row_idx, column=7)
        if g["status"] == "Lengkap":
            status_cell.fill, status_cell.font = done_fill, done_font
        elif g["status"] == "Sebagian":
            status_cell.fill, status_cell.font = partial_fill, partial_font
        else:
            status_cell.fill, status_cell.font = todo_fill, todo_font

    for col_idx, width in enumerate([6, 18, 15, 13, 16, 12, 14, 48], start=1):
        ws_sum.column_dimensions[get_column_letter(col_idx)].width = width

    # Sheet 2: Matriks Tugas M1-M16
    ws_mat = wb.create_sheet("Matriks Tugas")
    catalog = payload["taskCatalog"]
    mat_headers = ["Kelompok"] + [c["shortLabel"] for c in catalog] + ["Selesai", "Status"]
    ws_mat.append(mat_headers)
    for col_idx in range(1, len(mat_headers) + 1):
        cell = ws_mat.cell(row=1, column=col_idx)
        cell.fill = header_fill
        cell.font = header_font
        cell.alignment = Alignment(horizontal="center", vertical="center")
        cell.border = thin_border

    for r_idx, g in enumerate(payload["groups"], start=2):
        row_vals = [g["name"]]
        for t in g["tasks"]:
            row_vals.append("SUDAH" if t["done"] else "BELUM")
        row_vals.extend([f"{g['completedTasks']}/{g['totalTasks']}", g["status"]])
        ws_mat.append(row_vals)

        for col_idx in range(1, len(mat_headers) + 1):
            c = ws_mat.cell(row=r_idx, column=col_idx)
            c.border = thin_border
            if col_idx > 1:
                c.alignment = Alignment(horizontal="center", vertical="center")
            if 2 <= col_idx <= len(catalog) + 1:
                if c.value == "SUDAH":
                    c.fill, c.font = done_fill, done_font
                else:
                    c.fill, c.font = todo_fill, todo_font

    ws_mat.column_dimensions["A"].width = 16
    for i in range(2, len(catalog) + 2):
        ws_mat.column_dimensions[get_column_letter(i)].width = 9
    ws_mat.column_dimensions[get_column_letter(len(catalog) + 2)].width = 10
    ws_mat.column_dimensions[get_column_letter(len(catalog) + 3)].width = 13

    # Sheet 3: Detail File
    ws_det = wb.create_sheet("Detail File")
    det_headers = ["Kelompok", "Minggu", "Nama Tugas", "Jumlah File", "Nama File", "Ukuran", "Link File"]
    ws_det.append(det_headers)
    for col_idx in range(1, len(det_headers) + 1):
        cell = ws_det.cell(row=1, column=col_idx)
        cell.fill = header_fill
        cell.font = header_font
        cell.border = thin_border

    for g in payload["groups"]:
        for t in g["tasks"]:
            if not t["files"]:
                ws_det.append([g["name"], f"M{t['week']}", t["name"], 0, "(Belum ada file)", "-", t["webViewLink"]])
            else:
                for f in t["files"]:
                    ws_det.append(
                        [
                            g["name"],
                            f"M{t['week']}",
                            t["name"],
                            t["fileCount"],
                            f["name"],
                            f["sizeHuman"],
                            f.get("webViewLink") or t["webViewLink"],
                        ]
                    )

    for col_idx, width in enumerate([15, 10, 45, 13, 42, 12, 48], start=1):
        ws_det.column_dimensions[get_column_letter(col_idx)].width = width

    output_path.parent.mkdir(parents=True, exist_ok=True)
    wb.save(output_path)


def run_once(folder_id: str, min_files: int, demo: bool) -> dict[str, Any]:
    """Execute one scan (or demo generation) and save JSON + Excel outputs."""
    DATA_DIR.mkdir(parents=True, exist_ok=True)
    payload = generate_demo_payload(folder_id, min_files) if demo else scan_drive(folder_id, min_files)

    json_path = DATA_DIR / "rekap.json"
    xlsx_path = DATA_DIR / "rekap.xlsx"

    json_path.write_text(json.dumps(payload, indent=2, ensure_ascii=False), encoding="utf-8")
    export_excel(payload, xlsx_path)

    s = payload["summary"]
    print(
        f"[{payload['meta']['lastCheckedDisplay']}] "
        f"Selesai cek {s['totalGroups']} kelompok | "
        f"Lengkap: {s['lengkapCount']}, Sebagian: {s['sebagianCount']}, Belum: {s['belumCount']} | "
        f"Total file: {s['totalFiles']}"
    )
    return payload


def main() -> int:
    if load_dotenv is not None:
        load_dotenv(BASE_DIR / ".env")

    parser = argparse.ArgumentParser(description="Cek folder tugas Google Drive secara berkala.")
    parser.add_argument(
        "--folder-id",
        default=os.getenv("DRIVE_FOLDER_ID", DEFAULT_FOLDER_ID),
        help="ID folder Google Drive utama",
    )
    parser.add_argument(
        "--min-files",
        type=int,
        default=int(os.getenv("MIN_FILES_PER_TASK", "1")),
        help="Minimal jumlah file agar tugas dianggap sudah dikerjakan",
    )
    parser.add_argument(
        "--watch",
        action="store_true",
        help="Jalankan pengecekan secara berkala terus-menerus",
    )
    parser.add_argument(
        "--interval",
        type=int,
        default=int(os.getenv("CHECK_INTERVAL_MINUTES", "30")),
        help="Interval pengecekan berkala dalam menit (default: 30)",
    )
    parser.add_argument(
        "--interval-seconds",
        type=int,
        default=None,
        help="Opsional: interval pengecekan berkala dalam detik (menggantikan --interval)",
    )
    parser.add_argument(
        "--demo",
        action="store_true",
        help="Hasilkan data contoh tanpa koneksi Google Drive API",
    )
    args = parser.parse_args()

    if not args.watch:
        run_once(args.folder_id, args.min_files, args.demo)
        return 0

    sleep_seconds = max(1, args.interval_seconds) if args.interval_seconds is not None else max(1, args.interval) * 60
    unit_label = f"{sleep_seconds} detik" if args.interval_seconds is not None else f"{args.interval} menit"
    print(f"Memulai mode pemantauan berkala setiap {unit_label}. Tekan Ctrl+C untuk berhenti.")
    while True:
        try:
            run_once(args.folder_id, args.min_files, args.demo)
        except KeyboardInterrupt:
            print("\nDihentikan oleh pengguna.")
            return 0
        except Exception as exc:
            print(f"[ERROR] Gagal mengecek Drive: {exc}", file=sys.stderr)
        try:
            time.sleep(sleep_seconds)
        except KeyboardInterrupt:
            print("\nDihentikan oleh pengguna.")
            return 0


if __name__ == "__main__":
    raise SystemExit(main())
