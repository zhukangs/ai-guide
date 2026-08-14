from pathlib import Path
import re

from docx import Document
from docx.enum.section import WD_SECTION
from docx.enum.table import WD_CELL_VERTICAL_ALIGNMENT, WD_TABLE_ALIGNMENT
from docx.enum.text import WD_ALIGN_PARAGRAPH, WD_BREAK, WD_LINE_SPACING
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Inches, Pt, RGBColor


ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / "docs" / "机汤AI-创新大赛项目说明书-分享版.md"
OUTPUT = ROOT / "output" / "机汤AI-创新大赛项目说明书-分享版.docx"

NAVY = "15345B"
BLUE = "2864DC"
LIGHT_BLUE = "EEF4FF"
LIGHT_GRAY = "F4F6F9"
MID_GRAY = "667085"
INK = "172033"
WHITE = "FFFFFF"
FONT = "STSong"


def set_cell_shading(cell, fill):
    tc_pr = cell._tc.get_or_add_tcPr()
    shd = tc_pr.find(qn("w:shd"))
    if shd is None:
        shd = OxmlElement("w:shd")
        tc_pr.append(shd)
    shd.set(qn("w:fill"), fill)


def set_cell_margins(cell, top=100, start=120, bottom=100, end=120):
    tc_pr = cell._tc.get_or_add_tcPr()
    tc_mar = tc_pr.first_child_found_in("w:tcMar")
    if tc_mar is None:
        tc_mar = OxmlElement("w:tcMar")
        tc_pr.append(tc_mar)
    for m, value in (("top", top), ("start", start), ("bottom", bottom), ("end", end)):
        node = tc_mar.find(qn(f"w:{m}"))
        if node is None:
            node = OxmlElement(f"w:{m}")
            tc_mar.append(node)
        node.set(qn("w:w"), str(value))
        node.set(qn("w:type"), "dxa")


def set_repeat_table_header(row):
    tr_pr = row._tr.get_or_add_trPr()
    tbl_header = OxmlElement("w:tblHeader")
    tbl_header.set(qn("w:val"), "true")
    tr_pr.append(tbl_header)


def set_table_borders(table, color="D5DBE7", size="5"):
    tbl_pr = table._tbl.tblPr
    borders = tbl_pr.first_child_found_in("w:tblBorders")
    if borders is None:
        borders = OxmlElement("w:tblBorders")
        tbl_pr.append(borders)
    for edge in ("top", "left", "bottom", "right", "insideH", "insideV"):
        node = OxmlElement(f"w:{edge}")
        node.set(qn("w:val"), "single")
        node.set(qn("w:sz"), size)
        node.set(qn("w:space"), "0")
        node.set(qn("w:color"), color)
        borders.append(node)


def set_table_geometry(table, widths_dxa):
    total = sum(widths_dxa)
    tbl_pr = table._tbl.tblPr
    tbl_w = tbl_pr.first_child_found_in("w:tblW")
    tbl_w.set(qn("w:w"), str(total))
    tbl_w.set(qn("w:type"), "dxa")
    tbl_layout = OxmlElement("w:tblLayout")
    tbl_layout.set(qn("w:type"), "fixed")
    tbl_pr.append(tbl_layout)
    tbl_ind = OxmlElement("w:tblInd")
    tbl_ind.set(qn("w:w"), "120")
    tbl_ind.set(qn("w:type"), "dxa")
    tbl_pr.append(tbl_ind)
    grid = table._tbl.tblGrid
    for child in list(grid):
        grid.remove(child)
    for width in widths_dxa:
        col = OxmlElement("w:gridCol")
        col.set(qn("w:w"), str(width))
        grid.append(col)
    for row in table.rows:
        for idx, cell in enumerate(row.cells):
            tc_pr = cell._tc.get_or_add_tcPr()
            tc_w = tc_pr.find(qn("w:tcW"))
            tc_w.set(qn("w:w"), str(widths_dxa[idx]))
            tc_w.set(qn("w:type"), "dxa")


def set_font(run, size=None, bold=None, color=INK, italic=None):
    run.font.name = FONT
    run._element.get_or_add_rPr().rFonts.set(qn("w:eastAsia"), FONT)
    run._element.get_or_add_rPr().rFonts.set(qn("w:ascii"), FONT)
    run._element.get_or_add_rPr().rFonts.set(qn("w:hAnsi"), FONT)
    if size is not None:
        run.font.size = Pt(size)
    if bold is not None:
        run.bold = bold
    if italic is not None:
        run.italic = italic
    if color:
        run.font.color.rgb = RGBColor.from_string(color)


def add_rich_text(paragraph, text, size=10.5, color=INK, bold=False, italic=False):
    parts = re.split(r"(\*\*.*?\*\*)", text)
    for part in parts:
        if not part:
            continue
        is_bold = part.startswith("**") and part.endswith("**")
        value = part[2:-2] if is_bold else part
        run = paragraph.add_run(value)
        set_font(run, size=size, bold=(bold or is_bold), color=color, italic=italic)


def add_page_number(paragraph):
    paragraph.alignment = WD_ALIGN_PARAGRAPH.RIGHT
    run = paragraph.add_run("第 ")
    set_font(run, size=9, color=MID_GRAY)
    fld = OxmlElement("w:fldSimple")
    fld.set(qn("w:instr"), "PAGE")
    run._r.addnext(fld)
    run2 = paragraph.add_run(" 页")
    set_font(run2, size=9, color=MID_GRAY)


def style_document(doc):
    section = doc.sections[0]
    section.page_width = Inches(8.5)
    section.page_height = Inches(11)
    section.top_margin = Inches(0.82)
    section.bottom_margin = Inches(0.78)
    section.left_margin = Inches(0.9)
    section.right_margin = Inches(0.9)
    section.header_distance = Inches(0.4)
    section.footer_distance = Inches(0.4)

    normal = doc.styles["Normal"]
    normal.font.name = FONT
    normal._element.rPr.rFonts.set(qn("w:eastAsia"), FONT)
    normal._element.rPr.rFonts.set(qn("w:ascii"), FONT)
    normal._element.rPr.rFonts.set(qn("w:hAnsi"), FONT)
    normal.font.size = Pt(10.5)
    normal.font.color.rgb = RGBColor.from_string(INK)
    normal.paragraph_format.space_after = Pt(8)
    normal.paragraph_format.line_spacing = 1.32
    normal.paragraph_format.alignment = WD_ALIGN_PARAGRAPH.JUSTIFY

    specs = {
        "Heading 1": (18, NAVY, 18, 10),
        "Heading 2": (13.5, BLUE, 13, 6),
        "Heading 3": (11.5, NAVY, 9, 4),
    }
    for name, (size, color, before, after) in specs.items():
        style = doc.styles[name]
        style.font.name = FONT
        style._element.rPr.rFonts.set(qn("w:eastAsia"), FONT)
        style._element.rPr.rFonts.set(qn("w:ascii"), FONT)
        style._element.rPr.rFonts.set(qn("w:hAnsi"), FONT)
        style.font.size = Pt(size)
        style.font.bold = True
        style.font.color.rgb = RGBColor.from_string(color)
        style.paragraph_format.space_before = Pt(before)
        style.paragraph_format.space_after = Pt(after)
        style.paragraph_format.keep_with_next = True


def add_header_footer(section):
    hp = section.header.paragraphs[0]
    hp.alignment = WD_ALIGN_PARAGRAPH.LEFT
    hp.paragraph_format.space_after = Pt(0)
    run = hp.add_run("机汤AI  ·  AI 创新大赛项目说明书")
    set_font(run, size=8.5, bold=True, color=MID_GRAY)
    add_page_number(section.footer.paragraphs[0])


def add_cover(doc):
    p = doc.add_paragraph()
    p.paragraph_format.space_before = Pt(54)
    p.paragraph_format.space_after = Pt(18)
    p.alignment = WD_ALIGN_PARAGRAPH.CENTER
    run = p.add_run("AI 创新大赛项目说明书")
    set_font(run, size=11, bold=True, color=BLUE)

    p = doc.add_paragraph()
    p.alignment = WD_ALIGN_PARAGRAPH.CENTER
    p.paragraph_format.space_after = Pt(8)
    run = p.add_run("从“人找货”到\n“AI 帮人做决策”")
    set_font(run, size=30, bold=True, color=NAVY)

    p = doc.add_paragraph()
    p.alignment = WD_ALIGN_PARAGRAPH.CENTER
    p.paragraph_format.space_after = Pt(28)
    run = p.add_run("机汤AI——基于真实业务数据的 3C 数码租赁智能导购")
    set_font(run, size=14, bold=False, color=MID_GRAY)

    p = doc.add_paragraph()
    p.alignment = WD_ALIGN_PARAGRAPH.CENTER
    p.paragraph_format.space_before = Pt(18)
    p.paragraph_format.space_after = Pt(12)
    p.paragraph_format.left_indent = Inches(0.75)
    p.paragraph_format.right_indent = Inches(0.75)
    add_rich_text(p, "用户说人话，AI 调用真实业务数据，帮助用户选对商品、算清租金、降低决策成本。", size=13, color=NAVY, bold=True)
    pPr = p._p.get_or_add_pPr()
    shd = OxmlElement("w:shd")
    shd.set(qn("w:fill"), LIGHT_BLUE)
    pPr.append(shd)

    p = doc.add_paragraph()
    p.alignment = WD_ALIGN_PARAGRAPH.CENTER
    p.paragraph_format.space_before = Pt(80)
    for line in ("分享版", "2026 年 8 月 10 日"):
        run = p.add_run(line + "\n")
        set_font(run, size=10.5, color=MID_GRAY)
    doc.add_page_break()


def add_contents(doc):
    p = doc.add_paragraph("目录", style="Heading 1")
    p.paragraph_format.space_before = Pt(8)
    items = [
        "摘要",
        "1. 项目背景：租赁业务需要更好的决策服务",
        "2. 解决方案：能使用真实业务工具的智能租赁顾问",
        "3. 产品组成：用户端、运营端、服务端三端闭环",
        "4. 核心架构：One-Model + Tool-Use + Data Enrichment",
        "5. 五项关键创新",
        "6. 功能完成度",
        "7. 项目价值",
        "8. 安全、可信与边界",
        "9. 未来路线图",
        "10. 比赛演示建议",
        "11. 总结",
        "附录：答辩高频问题与技术栈",
    ]
    for idx, item in enumerate(items, 1):
        p = doc.add_paragraph()
        p.paragraph_format.left_indent = Inches(0.18)
        p.paragraph_format.space_after = Pt(7)
        p.paragraph_format.line_spacing = 1.1
        add_rich_text(p, f"{idx:02d}  {item}", size=10.5, color=NAVY, bold=(idx == 1))
    doc.add_page_break()


def parse_table(lines, start):
    rows = []
    i = start
    while i < len(lines) and lines[i].strip().startswith("|"):
        cells = [c.strip() for c in lines[i].strip().strip("|").split("|")]
        rows.append(cells)
        i += 1
    if len(rows) >= 2 and all(re.fullmatch(r":?-{3,}:?", c) for c in rows[1]):
        rows.pop(1)
    return rows, i


def add_table(doc, rows):
    cols = max(len(r) for r in rows)
    table = doc.add_table(rows=len(rows), cols=cols)
    table.alignment = WD_TABLE_ALIGNMENT.LEFT
    table.autofit = False
    if cols == 2:
        widths = [2700, 6660]
    elif cols == 3:
        widths = [2100, 3400, 3860]
    else:
        widths = [9360 // cols] * cols
        widths[-1] += 9360 - sum(widths)
    set_table_geometry(table, widths)
    set_table_borders(table)
    for r_idx, row in enumerate(table.rows):
        for c_idx, cell in enumerate(row.cells):
            cell.vertical_alignment = WD_CELL_VERTICAL_ALIGNMENT.CENTER
            set_cell_margins(cell)
            if r_idx == 0:
                set_cell_shading(cell, NAVY)
            text = rows[r_idx][c_idx] if c_idx < len(rows[r_idx]) else ""
            p = cell.paragraphs[0]
            p.alignment = WD_ALIGN_PARAGRAPH.LEFT
            p.paragraph_format.space_after = Pt(0)
            p.paragraph_format.line_spacing = 1.12
            add_rich_text(p, text, size=8.8 if cols >= 3 else 9.2, color=WHITE if r_idx == 0 else INK, bold=(r_idx == 0))
    set_repeat_table_header(table.rows[0])
    after = doc.add_paragraph()
    after.paragraph_format.space_after = Pt(2)


def add_image(doc, md_path, alt):
    image_path = (SOURCE.parent / md_path).resolve()
    p = doc.add_paragraph()
    p.alignment = WD_ALIGN_PARAGRAPH.CENTER
    p.paragraph_format.space_before = Pt(6)
    p.paragraph_format.space_after = Pt(4)
    run = p.add_run()
    width = Inches(2.45) if "h5" in str(image_path) else Inches(6.15)
    run.add_picture(str(image_path), width=width)


def add_body(doc):
    lines = SOURCE.read_text(encoding="utf-8").splitlines()
    # Skip source title block and begin at 摘要.
    start = next(i for i, line in enumerate(lines) if line.strip() == "## 摘要")
    lines = lines[start:]
    i = 0
    paragraph_buffer = []
    in_code = False
    code_lines = []

    def flush_paragraph():
        nonlocal paragraph_buffer
        if not paragraph_buffer:
            return
        text = "".join(s.strip() for s in paragraph_buffer)
        p = doc.add_paragraph()
        add_rich_text(p, text)
        paragraph_buffer = []

    while i < len(lines):
        raw = lines[i]
        line = raw.strip()
        if line.startswith("```"):
            flush_paragraph()
            if in_code:
                p = doc.add_paragraph()
                p.paragraph_format.left_indent = Inches(0.25)
                p.paragraph_format.right_indent = Inches(0.25)
                p.paragraph_format.space_before = Pt(5)
                p.paragraph_format.space_after = Pt(9)
                p.paragraph_format.line_spacing = 1.08
                pPr = p._p.get_or_add_pPr()
                shd = OxmlElement("w:shd")
                shd.set(qn("w:fill"), LIGHT_GRAY)
                pPr.append(shd)
                run = p.add_run("\n".join(code_lines))
                set_font(run, size=8.5, color=NAVY)
                code_lines = []
                in_code = False
            else:
                in_code = True
            i += 1
            continue
        if in_code:
            code_lines.append(raw)
            i += 1
            continue
        if not line or line == "---":
            flush_paragraph()
            i += 1
            continue
        if line.startswith("#"):
            flush_paragraph()
            level = len(line) - len(line.lstrip("#"))
            text = line[level:].strip()
            style = "Heading 1" if level == 2 else "Heading 2" if level == 3 else "Heading 3"
            if style == "Heading 1" and (text.startswith("5.") or text.startswith("8.") or text.startswith("附录")):
                doc.add_page_break()
            doc.add_paragraph(text, style=style)
            i += 1
            continue
        if line.startswith("|"):
            flush_paragraph()
            rows, i = parse_table(lines, i)
            add_table(doc, rows)
            continue
        image_match = re.fullmatch(r"!\[(.*?)\]\((.*?)\)", line)
        if image_match:
            flush_paragraph()
            add_image(doc, image_match.group(2), image_match.group(1))
            i += 1
            continue
        if line.startswith("*") and line.endswith("*") and not line.startswith("**"):
            flush_paragraph()
            p = doc.add_paragraph()
            p.alignment = WD_ALIGN_PARAGRAPH.CENTER
            p.paragraph_format.space_after = Pt(10)
            add_rich_text(p, line.strip("*"), size=8.5, color=MID_GRAY, italic=True)
            i += 1
            continue
        if line.startswith(">"):
            flush_paragraph()
            p = doc.add_paragraph()
            p.paragraph_format.left_indent = Inches(0.3)
            p.paragraph_format.right_indent = Inches(0.3)
            p.paragraph_format.space_before = Pt(5)
            p.paragraph_format.space_after = Pt(9)
            pPr = p._p.get_or_add_pPr()
            shd = OxmlElement("w:shd")
            shd.set(qn("w:fill"), LIGHT_BLUE)
            pPr.append(shd)
            add_rich_text(p, line.lstrip("> "), size=11, color=NAVY, bold=True)
            i += 1
            continue
        bullet = re.match(r"^-\s+(.*)$", line)
        numbered = re.match(r"^\d+\.\s+(.*)$", line)
        if bullet or numbered:
            flush_paragraph()
            style = "List Bullet" if bullet else "List Number"
            value = (bullet or numbered).group(1)
            p = doc.add_paragraph(style=style)
            p.paragraph_format.left_indent = Inches(0.48)
            p.paragraph_format.first_line_indent = Inches(-0.22)
            p.paragraph_format.space_after = Pt(4)
            p.paragraph_format.line_spacing = 1.2
            add_rich_text(p, value)
            i += 1
            continue
        paragraph_buffer.append(raw)
        i += 1
    flush_paragraph()


def main():
    OUTPUT.parent.mkdir(parents=True, exist_ok=True)
    doc = Document()
    style_document(doc)
    add_header_footer(doc.sections[0])
    add_cover(doc)
    add_contents(doc)
    add_body(doc)
    core = doc.core_properties
    core.title = "机汤AI——基于真实业务数据的 3C 数码租赁智能导购"
    core.subject = "AI 创新大赛项目说明书"
    core.author = "机汤AI项目组"
    core.keywords = "AI导购, 3C租赁, Tool-Use, 大模型, 创新大赛"
    doc.save(OUTPUT)
    print(OUTPUT)


if __name__ == "__main__":
    main()
