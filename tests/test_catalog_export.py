import copy
import csv
import json
import zipfile

from app.config import DEFAULT_CONFIG
from app.sync import catalog_export as ce

PRODUCTS = [
    {"id": 1, "sku": "A1", "name": "Stylo قلم", "status": "publish", "regular_price": "100",
     "sale_price": "", "price": "100", "manage_stock": True, "stock_quantity": 5,
     "stock_status": "instock", "categories": [{"name": "Stylo"}], "permalink": "http://x/a1",
     "images": [{"src": "http://x/a.jpg"}, {"src": "http://x/b.png"}]},
    {"id": 2, "sku": "B2", "name": "No photo", "status": "publish", "images": []},
    {"id": 3, "sku": "C3", "name": "Draft", "status": "draft", "images": [{"src": "http://x/c.jpg"}]},
]


class FakeClient:
    def __init__(self, *a):
        pass

    def fetch_all_products(self, fields=None):
        return PRODUCTS


def _cfg():
    c = copy.deepcopy(DEFAULT_CONFIG)
    c["woocommerce"].update(site_url="http://x", consumer_key="k", consumer_secret="s")
    return c


def test_csv_excludes_drafts_and_photoless(monkeypatch, tmp_path):
    monkeypatch.setattr(ce, "WooCommerceClient", FakeClient)
    out = tmp_path / "c.csv"
    rep = ce.export_catalog(_cfg(), str(out))
    rows = list(csv.DictReader(open(out, encoding="utf-8-sig")))
    assert rep["products"] == 1 and rows[0]["sku"] == "A1"
    assert rows[0]["stock_quantity"] == "5" and rows[0]["extra_image_urls"] == "http://x/b.png"


def test_include_photoless_and_json(monkeypatch, tmp_path):
    monkeypatch.setattr(ce, "WooCommerceClient", FakeClient)
    out = tmp_path / "c.json"
    ce.export_catalog(_cfg(), str(out), fmt="json", only_with_photos=False)
    assert [r["sku"] for r in json.load(open(out, encoding="utf-8"))] == ["A1", "B2"]


def test_photos_zip_named_by_sku(monkeypatch, tmp_path):
    monkeypatch.setattr(ce, "WooCommerceClient", FakeClient)

    class R:
        content = b"img"
        def raise_for_status(self): pass

    rep = ce.export_catalog(_cfg(), str(tmp_path / "c.csv"), photos_zip=True,
                            downloader=lambda url, timeout: R())
    assert rep["photos"] == 1
    assert zipfile.ZipFile(rep["zip_path"]).namelist() == ["A1.jpg"]
