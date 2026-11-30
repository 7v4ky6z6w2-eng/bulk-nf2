"""Export the live WooCommerce catalog to a file a partner can open directly.

Reads from WooCommerce (not Firebird) on purpose: that's what the public
store shows, it already has photo URLs, and only published products are
included -- so the partner never sees drafts. Output is CSV (UTF-8 with a
BOM so Excel shows Arabic/French accents correctly) or JSON, optionally
plus a zip of the product photos named by SKU.
"""

import csv
import json
import logging
import os
import re
import zipfile

import requests

from app.sync.woocommerce_client import WooCommerceClient

log = logging.getLogger(__name__)

FIELDS = ("id", "sku", "name", "status", "regular_price", "sale_price", "price",
          "manage_stock", "stock_quantity", "stock_status", "categories",
          "permalink", "images")
COLUMNS = ["sku", "name", "regular_price", "sale_price", "price", "stock_quantity",
           "stock_status", "category", "product_url", "image_url", "extra_image_urls"]


def _rows(products, only_with_photos):
    rows = []
    for p in products:
        if p.get("status") != "publish":
            continue
        images = [i.get("src") for i in (p.get("images") or []) if i.get("src")]
        if only_with_photos and not images:
            continue
        stock = p.get("stock_quantity") if p.get("manage_stock") else None
        rows.append({
            "sku": p.get("sku") or "",
            "name": p.get("name") or "",
            "regular_price": p.get("regular_price") or "",
            "sale_price": p.get("sale_price") or "",
            "price": p.get("price") or "",
            "stock_quantity": "" if stock is None else stock,
            "stock_status": p.get("stock_status") or "",
            "category": ", ".join(c.get("name", "") for c in (p.get("categories") or [])),
            "product_url": p.get("permalink") or "",
            "image_url": images[0] if images else "",
            "extra_image_urls": " | ".join(images[1:]),
        })
    return rows


def _safe(name):
    return re.sub(r"[^A-Za-z0-9._-]+", "_", name) or "product"


def _download_images(rows, zip_path, emit, get=requests.get):
    done = missing = 0
    with zipfile.ZipFile(zip_path, "w", zipfile.ZIP_STORED) as zf:
        for i, r in enumerate(rows, 1):
            url = r["image_url"]
            if not url:
                continue
            ext = os.path.splitext(url.split("?")[0])[1] or ".jpg"
            try:
                resp = get(url, timeout=30)
                resp.raise_for_status()
                zf.writestr(f"{_safe(r['sku'] or str(i))}{ext}", resp.content)
                done += 1
            except Exception as exc:  # noqa: BLE001 -- one bad image shouldn't stop the export
                missing += 1
                emit(f"Could not download photo for {r['sku']}: {exc}")
    return done, missing


def export_catalog(cfg, out_path, fmt="csv", only_with_photos=True,
                   photos_zip=False, log_fn=None, downloader=requests.get):
    """Returns {"products": N, "path": out_path, "zip_path": str|None,
    "photos": N, "photos_failed": N}."""
    emit = log_fn or (lambda m: log.info(m))
    wc = cfg["woocommerce"]
    client = WooCommerceClient(wc["site_url"], wc["consumer_key"], wc["consumer_secret"])
    products = client.fetch_all_products(fields=FIELDS)
    emit(f"{len(products)} product(s) fetched from the store.")
    rows = _rows(products, only_with_photos)
    emit(f"{len(rows)} published product(s) in the export"
         + (" (products without a photo left out)." if only_with_photos else "."))

    if fmt == "json":
        with open(out_path, "w", encoding="utf-8") as fh:
            json.dump(rows, fh, ensure_ascii=False, indent=2)
    else:
        with open(out_path, "w", encoding="utf-8-sig", newline="") as fh:
            w = csv.DictWriter(fh, fieldnames=COLUMNS)
            w.writeheader()
            w.writerows(rows)

    report = {"products": len(rows), "path": out_path, "zip_path": None,
              "photos": 0, "photos_failed": 0}
    if photos_zip:
        zip_path = os.path.splitext(out_path)[0] + "_photos.zip"
        report["photos"], report["photos_failed"] = _download_images(rows, zip_path, emit, downloader)
        report["zip_path"] = zip_path
        emit(f"{report['photos']} photo(s) saved to {zip_path}.")
    emit(f"Done: {out_path}")
    return report
