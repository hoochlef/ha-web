"""Build the formatted Word report from rapport-technique.md.

Requires python-docx. Run from any directory with:
    python docs/build_report_docx.py
"""

from pathlib import Path
import re

from docx import Document
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.enum.table import WD_TABLE_ALIGNMENT, WD_CELL_VERTICAL_ALIGNMENT
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Cm, Inches, Pt, RGBColor


ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / "docs" / "rapport-technique.md"
OUTPUT = ROOT / "docs" / "rapport-technique-ccdshop.docx"
NAVY = "14243B"
BLUE = "2271B1"
LIGHT = "EAF0F7"
PALE = "F4F6FA"


def shade(cell, fill):
    element = OxmlElement("w:shd")
    element.set(qn("w:fill"), fill)
    cell._tc.get_or_add_tcPr().append(element)


def cell_margins(cell):
    tc_pr = cell._tc.get_or_add_tcPr()
    margins = OxmlElement("w:tcMar")
    for name, value in (("top", 70), ("start", 85), ("bottom", 70), ("end", 85)):
        node = OxmlElement(f"w:{name}")
        node.set(qn("w:w"), str(value))
        node.set(qn("w:type"), "dxa")
        margins.append(node)
    tc_pr.append(margins)


def inline(paragraph, value):
    tokens = re.split(r"(\*\*.*?\*\*|`[^`]+`|\*[^*]+\*)", value)
    for token in tokens:
        if not token:
            continue
        if token.startswith("**") and token.endswith("**"):
            paragraph.add_run(token[2:-2]).bold = True
        elif token.startswith("`") and token.endswith("`"):
            run = paragraph.add_run(token[1:-1])
            run.font.name = "Consolas"
            run.font.size = Pt(8.5)
            run.font.color.rgb = RGBColor.from_string(BLUE)
        elif token.startswith("*") and token.endswith("*"):
            paragraph.add_run(token[1:-1]).italic = True
        else:
            paragraph.add_run(token)


def add_table(document, lines):
    parsed = []
    for line in lines:
        cells = [value.strip() for value in line.strip().strip("|").split("|")]
        if cells and all(re.fullmatch(r":?-{3,}:?", value.replace(" ", "")) for value in cells):
            continue
        parsed.append(cells)
    if not parsed:
        return
    count = max(map(len, parsed))
    table = document.add_table(rows=0, cols=count)
    table.alignment = WD_TABLE_ALIGNMENT.CENTER
    table.autofit = True
    table.style = "Table Grid"
    for row_index, values in enumerate(parsed):
        cells = table.add_row().cells
        for column, cell in enumerate(cells):
            cell.vertical_alignment = WD_CELL_VERTICAL_ALIGNMENT.CENTER
            cell_margins(cell)
            if row_index == 0:
                shade(cell, NAVY)
            elif row_index % 2 == 0:
                shade(cell, PALE)
            paragraph = cell.paragraphs[0]
            paragraph.paragraph_format.space_after = Pt(0)
            paragraph.paragraph_format.line_spacing = 1.0
            inline(paragraph, values[column] if column < len(values) else "")
            for run in paragraph.runs:
                run.font.name = "Aptos"
                run.font.size = Pt(7.6 if count >= 5 else 8.1)
                if row_index == 0:
                    run.bold = True
                    run.font.color.rgb = RGBColor(255, 255, 255)
    document.add_paragraph().paragraph_format.space_after = Pt(1)


def add_image(document, source, alt, relative_path):
    path = (source.parent / relative_path).resolve()
    if not path.exists():
        paragraph = document.add_paragraph(f"[Graphique manquant : {relative_path}]")
        paragraph.alignment = WD_ALIGN_PARAGRAPH.CENTER
        return
    paragraph = document.add_paragraph()
    paragraph.alignment = WD_ALIGN_PARAGRAPH.CENTER
    paragraph.paragraph_format.space_after = Pt(1)
    paragraph.add_run().add_picture(str(path), width=Inches(6.15))
    caption = document.add_paragraph()
    caption.alignment = WD_ALIGN_PARAGRAPH.CENTER
    caption.paragraph_format.space_after = Pt(5)
    run = caption.add_run(alt)
    run.italic = True
    run.font.size = Pt(8)
    run.font.color.rgb = RGBColor(91, 105, 122)


def make_document():
    source_text = SOURCE.read_text(encoding="utf-8")
    document = Document()
    section = document.sections[0]
    section.page_width = Cm(21)
    section.page_height = Cm(29.7)
    section.top_margin = Cm(1.7)
    section.bottom_margin = Cm(1.7)
    section.left_margin = Cm(1.8)
    section.right_margin = Cm(1.8)

    normal = document.styles["Normal"]
    normal.font.name = "Aptos"
    normal.font.size = Pt(9.5)
    normal.font.color.rgb = RGBColor(33, 48, 68)
    normal.paragraph_format.space_after = Pt(5)
    normal.paragraph_format.line_spacing = 1.06
    for name, size, color in (
        ("Title", 26, NAVY),
        ("Heading 1", 19, NAVY),
        ("Heading 2", 13, BLUE),
        ("Heading 3", 11, BLUE),
    ):
        style = document.styles[name]
        style.font.name = "Aptos Display"
        style.font.size = Pt(size)
        style.font.bold = True
        style.font.color.rgb = RGBColor.from_string(color)
        style.paragraph_format.space_before = Pt(8 if name != "Title" else 0)
        style.paragraph_format.space_after = Pt(5)
        style.paragraph_format.keep_with_next = True

    header = section.header.paragraphs[0]
    header.text = "ISET SOUSSE  |  MASTÈRE CCDAD  |  PROJET 04"
    header.alignment = WD_ALIGN_PARAGRAPH.RIGHT
    for run in header.runs:
        run.font.size = Pt(8)
        run.font.color.rgb = RGBColor(91, 105, 122)
    footer = section.footer.paragraphs[0]
    footer.alignment = WD_ALIGN_PARAGRAPH.CENTER
    run = footer.add_run("CCDAD-Shop · Rapport technique  |  ")
    run.font.size = Pt(8)
    run.font.color.rgb = RGBColor(91, 105, 122)
    page_field = OxmlElement("w:fldSimple")
    page_field.set(qn("w:instr"), "PAGE")
    footer._p.append(page_field)

    lines = source_text.splitlines()
    cover = True
    in_code = False
    code_lines = []
    index = 0
    while index < len(lines):
        value = lines[index]
        stripped = value.strip()
        if stripped == "<!-- PAGEBREAK -->":
            document.add_page_break()
            cover = False
            index += 1
            continue
        if stripped.startswith("```"):
            if not in_code:
                in_code, code_lines = True, []
            else:
                paragraph = document.add_paragraph()
                paragraph.paragraph_format.left_indent = Cm(0.35)
                paragraph.paragraph_format.space_before = Pt(2)
                paragraph.paragraph_format.space_after = Pt(6)
                paragraph.paragraph_format.keep_together = True
                shading = OxmlElement("w:shd")
                shading.set(qn("w:fill"), "F1F4F8")
                paragraph._p.get_or_add_pPr().append(shading)
                run = paragraph.add_run("\n".join(code_lines))
                run.font.name = "Consolas"
                run.font.size = Pt(7.5)
                run.font.color.rgb = RGBColor.from_string(NAVY)
                in_code = False
            index += 1
            continue
        if in_code:
            code_lines.append(value)
            index += 1
            continue
        if not stripped or stripped == "---":
            index += 1
            continue
        if stripped.startswith("|"):
            table_lines = []
            while index < len(lines) and lines[index].strip().startswith("|"):
                table_lines.append(lines[index])
                index += 1
            add_table(document, table_lines)
            continue
        image = re.match(r"!\[(.*?)\]\((.*?)\)", stripped)
        if image:
            add_image(document, SOURCE, image.group(1), image.group(2))
            index += 1
            continue
        if stripped.startswith("#"):
            level = len(stripped) - len(stripped.lstrip("#"))
            title = stripped[level:].strip()
            if cover and level == 1:
                paragraph = document.add_paragraph(style="Title")
                paragraph.alignment = WD_ALIGN_PARAGRAPH.CENTER
                paragraph.paragraph_format.space_before = Pt(92)
                paragraph.paragraph_format.space_after = Pt(10)
                inline(paragraph, title)
            elif cover and level == 2:
                paragraph = document.add_paragraph()
                paragraph.alignment = WD_ALIGN_PARAGRAPH.CENTER
                paragraph.paragraph_format.space_after = Pt(26)
                run = paragraph.add_run(title)
                run.bold = True
                run.font.name = "Aptos Display"
                run.font.size = Pt(20)
                run.font.color.rgb = RGBColor.from_string(BLUE)
            else:
                style = "Heading 1" if level == 1 else "Heading 2" if level == 2 else "Heading 3"
                paragraph = document.add_paragraph(style=style)
                inline(paragraph, title)
            index += 1
            continue
        if stripped.startswith(">"):
            paragraph = document.add_paragraph()
            paragraph.paragraph_format.left_indent = Cm(0.35)
            paragraph.paragraph_format.space_before = Pt(4)
            paragraph.paragraph_format.space_after = Pt(7)
            inline(paragraph, stripped.lstrip("> ").strip())
            for run in paragraph.runs:
                run.italic = True
                run.font.color.rgb = RGBColor.from_string(BLUE)
            shading = OxmlElement("w:shd")
            shading.set(qn("w:fill"), LIGHT)
            paragraph._p.get_or_add_pPr().append(shading)
            index += 1
            continue
        if stripped.startswith("- "):
            paragraph = document.add_paragraph(style="List Bullet")
            inline(paragraph, stripped[2:])
            index += 1
            continue
        numbered = re.match(r"\d+\.\s+(.*)", stripped)
        if numbered:
            paragraph = document.add_paragraph(style="List Number")
            inline(paragraph, numbered.group(1))
            index += 1
            continue
        paragraph = document.add_paragraph()
        if cover:
            paragraph.alignment = WD_ALIGN_PARAGRAPH.CENTER
            paragraph.paragraph_format.space_after = Pt(7)
        inline(paragraph, stripped)
        index += 1

    document.core_properties.title = "Rapport technique — CCDAD-Shop haute disponibilité"
    document.core_properties.subject = "Projet 04 — Administration système, Cloud, DevOps et SRE"
    document.core_properties.author = "Omrane HAHA; Amine Hochlef"
    document.core_properties.keywords = "HAProxy, Keepalived, WordPress, Redis, NFS, SRE"
    document.save(OUTPUT)
    print(f"Generated {OUTPUT} ({OUTPUT.stat().st_size} bytes)")
    print(f"Explicit report page breaks: {source_text.count('<!-- PAGEBREAK -->')}")


if __name__ == "__main__":
    make_document()
