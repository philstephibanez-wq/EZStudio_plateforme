"""Helpers partagés des scripts d'export EZS_lab (sqlite).

Chaque script est exécuté directement : le répertoire scripts/ est sur sys.path,
`import _common` fonctionne sans configuration.
"""
from __future__ import annotations

import sqlite3
from typing import Any


def rows(conn: sqlite3.Connection, sql: str, params: tuple[Any, ...] = ()) -> list[dict[str, Any]]:
    cur = conn.execute(sql, params)
    cols = [d[0] for d in cur.description]
    return [dict(zip(cols, row)) for row in cur.fetchall()]


def table_exists(conn: sqlite3.Connection, name: str) -> bool:
    return (
        conn.execute(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?",
            (name,),
        ).fetchone()[0]
        > 0
    )
