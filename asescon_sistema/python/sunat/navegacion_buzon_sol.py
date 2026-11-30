                                                 
from __future__ import annotations
import re
from acceso_sol import frames, origen_sol, ErrorAccesoSol


def rango_pager_sol(page):
    encontrados = []

    for marco in frames(page):
        if not origen_sol(marco.url):
            continue

        if not marco.locator('#listaMensajes:visible').count():
            continue

        for contador in marco.locator('#pager .cant-correo:visible').all():
            texto = contador.inner_text(timeout=1500)

            m = re.fullmatch(
                r'\s*(\d+)\s*[-–]\s*(\d+)\s+de\s+(\d+)\s*',
                texto,
                re.I
            )

            if m:
                encontrados.append((marco, tuple(map(int, m.groups()))))

    if len(encontrados) > 1:
        raise ErrorAccesoSol(
            'SOL_PAGER_AMBIGUO',
            'Existe mas de un contador visible.'
        )

    return encontrados[0] if encontrados else None


def siguiente_pagina_sol(page):
    oficial = rango_pager_sol(page)

    if oficial is not None:
        marco, (_, fin, total) = oficial

        if fin >= total:
            return None

        botones = marco.locator('#pager button.nextCorreo:visible')

        if botones.count() == 1 and botones.first.is_enabled():
            return botones.first

        raise ErrorAccesoSol(
            'SOL_PAGER_SIN_AVANCE',
            'Existe otra pagina, pero su boton no esta disponible.'
        )

                                                                                      
    selectores=(
        'button.mat-paginator-navigation-next',
        'button[aria-label*="siguiente" i]',
        'button[aria-label*="next page" i]',
        '.p-paginator-next',
        '.pagination a[rel="next"]',
        '.pagination button[aria-label*="next" i]',
        'a[rel="next"]',
        '.pagination li.next a',
        'input[value="Siguiente" i]',
        'a[title="Siguiente" i]',
        'button[title="Siguiente" i]',
    )
    for f in frames(page):
        if not origen_sol(f.url):
            continue

        disponibles = selectores

        if f.locator('#listaMensajes:visible').count():
            disponibles += (
                'a[aria-label="Siguiente" i]',
                'button[title="Página siguiente" i]',
                'a[title="Página siguiente" i]',
                'button:text-is("Siguiente")',
                'a:text-is("Siguiente")',
                'button:text-is("Página siguiente")',
                'a:text-is("Página siguiente")',
            )

        for css in disponibles:
            try:
                for boton in f.locator(css).all():
                    if not boton.is_visible() or not boton.is_enabled():continue
                    if str(boton.get_attribute('aria-disabled') or '').lower()=='true':continue
                    if boton.evaluate("e => !!e.closest('[aria-disabled=\"true\"], .disabled, .inactive')"):continue
                    clase=(boton.get_attribute('class') or '').lower()
                    if re.search(r'\b(?:disabled|inactive)\b',clase):continue
                    return boton
            except Exception:continue
    return None

