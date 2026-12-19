const fs = require('fs');
const path = require('path');
const { test, expect } = require('@playwright/test');

const MODULES = [
  'auth',
  'dashboard',
  'socios',
  'categorias',
  'cuotas',
  'configuracion',
  'usuarios',
  'contable',
  'facturacion',
];
const FRONTEND_API_DIRS = [
  'Dashboard',
  'Socios',
  'Categorias',
  'Cuotas',
  'Configuracion',
  'Contable',
];
const TECHNICAL_MODULES = ['testing_cleanup', 'testing_safety'];

const SMART_SCROLL_SURFACE_MANIFEST = {
  'src/components/Categorias/secciones/CategoriasModule.jsx': 'bodyRef={tableBodyRef}',
  'src/components/Configuracion/secciones/ConfiguracionModule.jsx': 'externalBodyRef={tableBodyRef}',
  'src/components/Configuracion/secciones/ContableConfiguracion.jsx': 'bodyRef={setTableBodyRef}',
  'src/components/Configuracion/secciones/UsuariosConfiguracion.jsx': 'ref={setTableBodyRef}',
  'src/components/Cuotas/Cuotas.jsx': 'bodyRef={tableBodyRef}',
  'src/components/Socios/Socios.jsx': 'bodyRef={tableBodyRef}',
  'src/components/Socios/secciones/Familias.jsx': 'bodyRef={tableBodyRef}',
};

const EXPORT_SURFACE_MANIFEST = {
  'src/components/Socios/Socios.jsx': 1,
  'src/components/Socios/secciones/Familias.jsx': 1,
  'src/components/Cuotas/Cuotas.jsx': 1,
  'src/components/Contable/Contable.jsx': 1,
  'src/components/Contable/IngresosSociosView.jsx': 2,
};


const MODAL_SURFACE_MANIFEST = {
  'src/components/Categorias/secciones/CategoriasModule.jsx': { CrudModal: 2, ModalEliminarGlobal: 2, InfoModal: 1 },
  'src/components/Configuracion/secciones/ConfiguracionModule.jsx': { CrudModal: 1, ModalEliminarGlobal: 2 },
  'src/components/Configuracion/secciones/ContableConfiguracion.jsx': { CrudModal: 1, ModalEliminarGlobal: 2 },
  'src/components/Configuracion/secciones/UsuariosConfiguracion.jsx': { CrudModal: 1, ModalEliminarGlobal: 2 },
  'src/components/Contable/Contable.jsx': { CrudModal: 4, SummaryDetailModal: 1, ModalExportarGlobal: 1, ModalEliminarGlobal: 1 },
  'src/components/Contable/IngresosSociosView.jsx': { CrudModal: 1, ModalExportarGlobal: 2, BalanceModal: 1, ModalMotivoGlobal: 1 },
  'src/components/Cuotas/Cuotas.jsx': { ModalExportarGlobal: 1, ModalPagoCuota: 1, ModalComprobantePago: 1, ModalCodigoBarras: 1, ModalEliminarGlobal: 3 },
  'src/components/Cuotas/modales/ModalCodigoBarras.jsx': { CrudModal: 1, ModalEliminarGlobal: 1 },
  'src/components/Cuotas/modales/ModalFacturaPago.jsx': { CrudModal: 1 },
  'src/components/Cuotas/modales/ModalPagoCuota.jsx': { CrudModal: 1 },
  'src/components/Principal/Principal.jsx': { ModalPerfil: 1, LogoutModal: 1 },
  'src/components/Socios/Socios.jsx': { ModalExportarGlobal: 1, CrudModal: 2, InfoModal: 1, ModalMotivoGlobal: 1, ModalEliminarGlobal: 2 },
  'src/components/Socios/secciones/Familias.jsx': { ModalExportarGlobal: 1, CrudModal: 1, InfoModal: 1, ModalEliminarGlobal: 2 },
};


const RAW_DIALOG_SURFACE_MANIFEST = {
  'src/components/Principal/Principal.jsx': 1,
  'src/components/Perfil/ModalPerfil.jsx': 1,
  'src/components/Socios/Socios.jsx': 1,
};

const UI_COVERAGE_EVIDENCE = {
  socios_id_y_salida_segura: {
    spec: '02-socios.spec.js',
    tokens: ["getByLabel('ID'", 'ID reservado para el nuevo socio', 'ID actual del socio', '¿Salir sin guardar?', 'Sí, salir'],
  },
  socios_id_motivo_paginacion: {
    spec: '10-cobertura-ui-total.spec.js',
    tokens: ['búsqueda exacta por ID', 'Paginación de socios', 'Referencia de último contacto', 'Motivo de baja', 'Ver motivo de baja completo'],
  },
  cuotas_contado_anual_ui: {
    spec: '10-cobertura-ui-total.spec.js',
    tokens: ['Contado Anual se registra desde UI', 'Eliminar Contado Anual', 'modalidad exclusiva', 'Paginación de cuotas'],
  },
  exportaciones_alcances_reales: {
    spec: '10-cobertura-ui-total.spec.js',
    tokens: ['registros visibles', 'detalle completo'],
  },
  contable_opciones_inline: {
    spec: '10-cobertura-ui-total.spec.js',
    tokens: ['AGREGAR NUEVA OPCIÓN', 'CATEGORIA_INGRESO', 'CONCEPTO_INGRESO', 'CATEGORIA_EGRESO', 'CONCEPTO_EGRESO'],
  },
  contable_comprobante_ui: {
    spec: '10-cobertura-ui-total.spec.js',
    tokens: ['Ver comprobante', 'contable_egreso_archivo', 'Vista previa del comprobante'],
  },
  balance_tres_pestanas: {
    spec: '10-cobertura-ui-total.spec.js',
    tokens: ['Inscripciones', 'Bajas', 'Deudores por período', 'Secciones del balance anual'],
  },
  configuracion_contable_cinco_listas: {
    spec: '10-cobertura-ui-total.spec.js',
    tokens: ['Personas / proveedores', 'Categorías de ingresos', 'Conceptos de ingresos', 'Categorías de egresos', 'Conceptos de egresos'],
  },
  errores_seguros_adicionales: {
    spec: '10-cobertura-ui-total.spec.js',
    tokens: ['ESTADO_ESTRUCTURAL', 'FILTRO_PERIODO_INVALIDO', 'TIPO_OPCION_INVALIDO', 'ESTADO_OPCION_INVALIDO', 'OPCION_CONTABLE_INVALIDA'],
  },
  dashboard_indicadores_generales: {
    spec: '04-dashboard.spec.js',
    tokens: ['Indicadores generales', 'Calidad general de datos', 'Personas activas', 'Socios de baja', 'Con categoría', 'Cobros del mes'],
  },
  shell_microacciones: {
    spec: '01-navegacion.spec.js',
    tokens: ['dblclick()', '.pp-drawerOverlay', 'overlay.click'],
  },
  familias_quitar_antes_de_guardar: {
    spec: '02-socios.spec.js',
    tokens: ['Quitar a ${firstData.nombre}', 'reversible', 'firstOptionAgain'],
  },
  familias_eliminacion_definitiva_inactiva: {
    spec: '02-socios.spec.js',
    tokens: [
      'BAJA PREVIA A ELIMINAR',
      'La familia fue eliminada definitivamente. Sus socios quedaron sin familia.',
      'FAMILIA_NO_ENCONTRADA',
    ],
  },
  cuotas_chips_y_limpieza: {
    spec: '05-cuotas.spec.js',
    tokens: ['Limpiar búsqueda', 'Eliminar filtro Estado:', 'Eliminar filtro Cobrador:', 'Eliminar filtro Medio:'],
  },
  cuotas_familias_regresiones: {
    spec: '05-cuotas.spec.js',
    tokens: [
      'familia creada dentro del bimestre sigue visible sin descuento y cobra la categoría de cada integrante',
      'desvincular o dar de baja una familia quita inmediatamente los integrantes viejos de Cuotas',
      'la baja familiar corta el presente sin borrar la composición de períodos anteriores',
      'un modal familiar viejo no puede cobrar integrantes después de una baja',
      'pago familiar acepta sólo los integrantes realmente cobrables del contexto',
      'una cotización familiar vieja no puede cobrar un importe recalculado silenciosamente',
      'un descuento enviado al historial deja de descontar inmediatamente aunque su vigencia_hasta sea hoy',
      'PAGO_FAMILIAR_DESACTUALIZADO',
      'monto_esperado',
      'vinculos_historicos_preservados',
      'regresión UI: familia sin descuento sigue visible, muestra integrantes y cobra la categoría propia de cada socio',
      'Descuento vigente 0.00%',
      'cuotas_contextos_pago',
      'porcentaje_descuento_familiar',
      'tipo_pago',
      'porcentaje_descuento_familiar_pago',
      'MONTO_PERSONALIZADO',
      'DESCUENTO_FAMILIAR',
      'expectedDiscountedAmount',
      'regresión UI: pago familiar omite integrantes ya pagados y registra solamente los pendientes',
      'Hay cuotas ya pagadas en la selección.',
      'Registrar pago familiar \\(1 cuota\\)',
    ],
  },
  socios_chips_y_estado_info: {
    spec: '08-blindaje-modulos.spec.js',
    tokens: ['Limpiar búsqueda', 'Eliminar filtro Estado:', 'Información sobre Estados', 'estados auxiliares'],
  },
  integridad_historica_real: {
    spec: '11-blindaje-final.spec.js',
    tokens: ['BAJA_SUPERPONE_FAMILIA', 'CRONOLOGIA_SOCIO_INVALIDA', 'FAMILIA_INTERVALO_SUPERPUESTO', 'FECHA_INGRESO_AFECTA_HISTORIAL'],
  },
  limite_archivo_real: {
    spec: '11-blindaje-final.spec.js',
    tokens: ['ARCHIVO_DEMASIADO_GRANDE', '10 * 1024 * 1024'],
  },
  paginacion_determinista: {
    spec: '11-blindaje-final.spec.js',
    tokens: ['por_pagina: 1', 'paginación UI ejecuta siempre Siguiente y Anterior', 'sociosRequestedPages.includes(2)', 'cuotasRequestedPages.includes(2)'],
  },
  balance_cargar_todos: {
    spec: '11-blindaje-final.spec.js',
    tokens: ['Cargar todos ejecuta la rama >100', 'Quedan 1 registros más', 'PW E2E CARGAR TODOS 101'],
  },
  balance_regresion_historica_controlada: {
    spec: '09-contable.spec.js',
    tokens: [
      'Balance anual reconstruye deuda histórica, pagos, condonaciones, contado anual, altas e inscripción',
      'BALANCE DEUDA DESDE ALTA',
      'BALANCE PAGO Y CONDONACION',
      'BALANCE CONTADO ANUAL',
      'BALANCE INSCRIPCION',
      'BALANCE BAJA CONTROLADA',
      'registrationGroupAmount',
      'debtGroupAmount',
      'Seleccioná un rango de fechas válido.',
    ],
  },
  scroll_inteligente_regresion_real: {
    spec: '13-regresiones-20260825.spec.js',
    tokens: [
      'useSmartScrollRefresh conserva scroll vertical, horizontal y de ventana',
      'Contabilidad conserva posición al eliminar y recargar Otros ingresos',
      'forceScrollableTable',
      'expectScrollRestored',
      'action=categorias_listar',
      'action=contable_ingresos_listar',
    ],
  },
  eliminacion_socio_trazabilidad_transversal: {
    spec: '12-eliminacion-trazabilidad.spec.js',
    tokens: [
      'Familias cierra el vínculo operativo pero conserva integrante, DNI y búsqueda histórica',
      'Dashboard y Configuración dejan de contar al eliminado como socio actual',
      'Resumen y Balance conservan cuotas, inscripción e identidad histórica',
      'Balance histórico de deudores conserva el DNI archivado',
      'Ingresos de socios permite buscar y exportar los movimientos preservados',
      'cantidad_usos_protegidos',
      "format, extension] of [['Excel', '.xlsx'], ['PDF', '.pdf']]",
    ],
  },
};

const FUNCTIONAL_FILTER_EVIDENCE = {
  socios_principales: {
    spec: '02-socios.spec.js',
    tokens: ["getByLabel('Socio'", "getByLabel('ID'", "getByLabel('Categoría')", "name: 'Vigentes'", "name: 'Bajas'"],
  },
  socios_avanzados: {
    spec: '08-blindaje-modulos.spec.js',
    tokens: ['Tipo de sangre', 'Pagos', 'Último contacto', 'Fecha de ingreso', 'Mostrar Todos'],
  },
  familias: {
    spec: '02-socios.spec.js',
    tokens: ['familias_listar', 'firstData.dni', "name: 'Bajas'", "name: 'Activas'"],
  },
  categorias: {
    spec: '03-categorias.spec.js',
    tokens: ["name: 'Activas'", "name: 'Dadas de baja'", "name: 'Historial'", "name: 'Búsqueda'"],
  },
  cuotas: {
    spec: '05-cuotas.spec.js',
    tokens: ['Seleccionar todo lo filtrado', 'Mostrar Todos', "'Estado'", "'Cobrador'", "'Medio de pago'", "name: 'Socio'", "name: 'ID'"],
  },
  configuracion: {
    spec: '06-configuracion.spec.js',
    tokens: ["name: 'Buscar'", 'Catálogos generales'],
  },
  usuarios: {
    spec: '06-configuracion.spec.js',
    tokens: ['Configuración de usuarios', "name: 'Dados de baja'", "name: 'Activos'", "name: 'Buscar'"],
  },
  contable: {
    spec: '09-contable.spec.js',
    tokens: ["getByLabel('Categoría'", "getByLabel('Medio de pago'", "getByLabel('Mes'", "name: 'Socio'", "name: 'ID'", 'contable_ingresos_socios', 'contable_balance', 'balanceSearch'],
  },
};

function frontendRoot() {
  return path.resolve(__dirname, '..');
}

function backendRoot() {
  const configured = String(process.env.PW_BACKEND_DIR || '').trim();
  if (configured) return path.resolve(frontendRoot(), configured);
  return path.resolve(frontendRoot(), '..', 'backend');
}

function read(file) {
  return fs.readFileSync(file, 'utf8');
}

function actionsFromRouteFile(file) {
  const actions = new Set();
  if (!fs.existsSync(file)) return [];
  for (const match of read(file).matchAll(/->register\(\s*['"]([^'"]+)['"]/g)) {
    actions.add(match[1]);
  }
  return [...actions].sort();
}

function registeredActions() {
  const root = backendRoot();
  const actions = new Set(['health']);
  for (const moduleName of MODULES) {
    const file = path.join(root, 'modules', moduleName, 'routes.php');
    expect(fs.existsSync(file), `No existe ${file}`).toBe(true);
    for (const action of actionsFromRouteFile(file)) actions.add(action);
  }
  return [...actions].sort();
}

function technicalActions() {
  const root = backendRoot();
  const actions = new Set();
  for (const moduleName of TECHNICAL_MODULES) {
    const file = path.join(root, 'modules', moduleName, 'routes.php');
    for (const action of actionsFromRouteFile(file)) actions.add(action);
  }
  return [...actions].sort();
}

function frontendApiActions() {
  const root = path.join(frontendRoot(), 'src', 'components');
  const actions = new Set();
  for (const componentName of FRONTEND_API_DIRS) {
    const apiDir = path.join(root, componentName, 'api');
    if (!fs.existsSync(apiDir)) continue;
    for (const entry of fs.readdirSync(apiDir)) {
      if (!entry.endsWith('.js')) continue;
      const source = read(path.join(apiDir, entry));
      for (const match of source.matchAll(/api(?:Get|Post|Put|Delete|FormPost|Download)\(\s*['"]([^'"]+)['"]/g)) {
        actions.add(match[1]);
      }
    }
  }
  return [...actions].sort();
}


function frontendExportModalOccurrences() {
  const root = frontendRoot();
  const actual = {};
  const visit = (dir) => {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
      const full = path.join(dir, entry.name);
      if (entry.isDirectory()) visit(full);
      else if (entry.isFile() && entry.name.endsWith('.jsx')) {
        const source = read(full);
        const count = [...source.matchAll(/<ModalExportarGlobal\b/g)].length;
        if (count) actual[path.relative(root, full).replace(/\\/g, '/')] = count;
      }
    }
  };
  visit(path.join(root, 'src', 'components'));
  return actual;
}


function frontendModalOccurrences() {
  const root = frontendRoot();
  const componentRoot = path.join(root, 'src', 'components');
  const modalNames = [
    'CrudModal',
    'InfoModal',
    'ModalEliminarGlobal',
    'ModalMotivoGlobal',
    'ModalExportarGlobal',
    'ModalComprobantePago',
    'ModalCodigoBarras',
    'ModalPagoCuota',
    'BalanceModal',
    'SummaryDetailModal',
    'ModalPerfil',
    'LogoutModal',
  ];
  const expression = new RegExp(`<(${modalNames.join('|')})\\b`, 'g');
  const actual = {};

  for (const relative of Object.keys(MODAL_SURFACE_MANIFEST)) {
    const file = path.join(root, relative);
    expect(fs.existsSync(file), `Falta superficie modal inventariada: ${relative}`).toBe(true);
    const counts = {};
    for (const match of read(file).matchAll(expression)) {
      counts[match[1]] = (counts[match[1]] || 0) + 1;
    }
    if (Object.keys(counts).length) actual[relative] = counts;
  }

  // Si aparece un modal de aplicación en un archivo que no está en el manifiesto,
  // también debe bloquear el release. Excluimos implementaciones Global: allí se
  // define la infraestructura, no una apertura de negocio concreta.
  const visit = (dir) => {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
      const full = path.join(dir, entry.name);
      if (entry.isDirectory()) visit(full);
      else if (entry.isFile() && entry.name.endsWith('.jsx')) {
        const relative = path.relative(root, full).replace(/\\/g, '/');
        if (relative.includes('/Global/')) continue;
        const matches = [...read(full).matchAll(expression)];
        if (matches.length && !Object.prototype.hasOwnProperty.call(MODAL_SURFACE_MANIFEST, relative)) {
          actual[relative] = matches.reduce((counts, match) => {
            counts[match[1]] = (counts[match[1]] || 0) + 1;
            return counts;
          }, {});
        }
      }
    }
  };
  visit(componentRoot);
  return actual;
}


function frontendRawDialogOccurrences() {
  const root = frontendRoot();
  const componentRoot = path.join(root, 'src', 'components');
  const actual = {};
  const visit = (dir) => {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
      const full = path.join(dir, entry.name);
      if (entry.isDirectory()) visit(full);
      else if (entry.isFile() && entry.name.endsWith('.jsx')) {
        const relative = path.relative(root, full).replace(/\\/g, '/');
        if (relative.includes('/Global/')) continue;
        const source = read(full);
        const count = [...source.matchAll(/role\s*=\s*["']dialog["']/g)].length;
        if (count) actual[relative] = count;
      }
    }
  };
  visit(componentRoot);
  return actual;
}

function frontendSmartScrollSurfaces() {
  const root = frontendRoot();
  const componentRoot = path.join(root, 'src', 'components');
  const actual = [];
  const visit = (dir) => {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
      const full = path.join(dir, entry.name);
      if (entry.isDirectory()) visit(full);
      else if (entry.isFile() && entry.name.endsWith('.jsx')) {
        const source = read(full);
        if (source.includes('useSmartScrollRefresh(')) {
          actual.push(path.relative(root, full).replace(/\\/g, '/'));
        }
      }
    }
  };
  visit(componentRoot);
  return actual.sort();
}

function specSources({ includeTransversal = true } = {}) {
  return fs.readdirSync(__dirname)
    .filter((name) => name.endsWith('.spec.js'))
    .filter((name) => name !== path.basename(__filename))
    .filter((name) => includeTransversal || name !== '00-contratos-seguridad.spec.js')
    .map((name) => ({ name, source: read(path.join(__dirname, name)) }));
}

function operationalActionsBySpec({ includeTransversal = true } = {}) {
  const evidence = new Map();
  const add = (action, specName, expression) => {
    if (!evidence.has(action)) evidence.set(action, []);
    evidence.get(action).push({ specName, expression });
  };

  for (const { name, source } of specSources({ includeTransversal })) {
    // Sólo cuenta cuando el spec pasa el action literal a una función que
    // efectivamente dispara HTTP. Arrays de permisos o comentarios no cuentan.
    for (const match of source.matchAll(/(?:apiCall|apiResult|expectApiError|apiMultipartCall|apiBinaryResult)\s*\(\s*[^,]+,\s*['"]([^'"]+)['"]/g)) {
      add(match[1], name, match[0]);
    }
    for (const match of source.matchAll(/actionUrl\s*\(\s*['"]([^'"]+)['"]/g)) {
      add(match[1], name, match[0]);
    }
    for (const match of source.matchAll(/[?&]action=([a-zA-Z0-9_]+)/g)) {
      add(match[1], name, match[0]);
    }
  }

  return evidence;
}


function securityMatrixActions() {
  const source = read(path.join(__dirname, '00-contratos-seguridad.spec.js'));
  return [...new Set(
    [...source.matchAll(/\[\s*['"]([a-zA-Z0-9_]+)['"]\s*,\s*['"](?:GET|POST|PUT|DELETE)['"]\s*\]/g)]
      .map((match) => match[1]),
  )].sort();
}

function backendModuleSources(moduleName) {
  const moduleDir = path.join(backendRoot(), 'modules', moduleName);
  const chunks = [];
  const visit = (dir) => {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
      const full = path.join(dir, entry.name);
      if (entry.isDirectory()) visit(full);
      else if (entry.isFile() && entry.name.endsWith('.php')) chunks.push(read(full));
    }
  };
  visit(moduleDir);
  return chunks.join('\n');
}

test.describe('Release gate · cobertura funcional total', () => {
  test('toda ruta funcional backend, incluida Contabilidad, tiene ejecución HTTP real en algún spec', async () => {
    const actions = registeredActions();
    const moduleEvidence = operationalActionsBySpec({ includeTransversal: false });
    const allEvidence = operationalActionsBySpec({ includeTransversal: true });

    for (const action of actions) {
      const evidence = (action === 'health' ? allEvidence : moduleEvidence).get(action) || [];
      expect(
        evidence.length,
        `La acción ${action} existe en backend pero ningún spec la ejecuta mediante un helper HTTP. ` +
          'Una mera mención textual no cuenta como cobertura.',
      ).toBeGreaterThan(0);
    }
  });

  test('la matriz transversal de autenticación y métodos incluye cada action funcional y técnica', async () => {
    const expected = [...new Set([...registeredActions(), ...technicalActions()])].sort();
    const matrix = securityMatrixActions();
    const missing = expected.filter((action) => !matrix.includes(action));
    const unknown = matrix.filter((action) => !expected.includes(action));
    expect(missing, `Actions sin prueba transversal de seguridad: ${missing.join(', ')}`).toEqual([]);
    expect(unknown, `Actions en la matriz de seguridad que ya no existen: ${unknown.join(', ')}`).toEqual([]);
  });

  test('guardas defensivas críticas no forzables destructivamente siguen presentes en producción', async () => {
    // Estos caminos requieren corrupción, carreras o estados peligrosos que no
    // se provocan contra una base operativa. El gate sí evita que desaparezcan.
    const guards = {
      socios: [
        'RELACION_INVALIDA',
        'SOCIO_DELETE_RELACION_BLOQUEANTE',
        'SOCIO_DELETE_DB_ERROR',
        'SOCIO_DELETE_ERROR',
        'FAMILIA_ACTIVA_NO_ELIMINABLE',
      ],
      categorias: ['ESQUEMA_DESCUENTOS_DESACTUALIZADO'],
      cuotas: [
        'CODIGO_BARRA_INVALIDO',
        'CUOTAS_SCHEMA_INVALIDO',
        'PAGO_NO_ELIMINADO',
        'MEDIO_PAGO_INSCRIPCION_INVALIDO',
        'MONTO_INSCRIPCION_INVALIDO',
        'INSCRIPCION_YA_REGISTRADA',
        'INSCRIPCION_NO_ELIMINADA',
      ],
      usuarios: ['ULTIMO_ADMIN_ACTIVO'],
      contable: [
        'CONTABLE_DESCUADRE_INGRESOS',
        'CONTABLE_DESCUADRE_COBRANZA',
        'CONTABLE_DESCUADRE_PADRON',
        'CONTABLE_DESCUADRE_JERARQUIA',
        'CONTABLE_DESCUADRE_ESTADOS',
        'CONTABLE_DESCUADRE_ANUAL',
        'CONTABLE_DESCUADRE_MEDIOS',
        'CONTABLE_DESCUADRE_MEDIOS_RESUMEN',
        'CONTABLE_DESCUADRE_CATEGORIAS_INGRESOS',
        'CONTABLE_DESCUADRE_CATEGORIAS_EGRESOS',
        'CONTABLE_DESCUADRE_RESULTADO_MENSUAL',
        'BALANCE_DESCUADRE_INSCRIPCIONES',
        'BALANCE_DESCUADRE_ESTADOS_INSCRIPCION',
        'BALANCE_DESCUADRE_PERIODOS_INSCRIPCION',
        'BALANCE_DESCUADRE_BAJAS',
        'BALANCE_DESCUADRE_PERIODOS_BAJAS',
        'BALANCE_DESCUADRE_DEUDORES',
        'BALANCE_DESCUADRE_PERIODOS_DEUDORES',
        'TIPO_ARCHIVO_INVALIDO',
        'ARCHIVO_FORBIDDEN',
      ],
    };

    for (const [moduleName, codes] of Object.entries(guards)) {
      const source = backendModuleSources(moduleName);
      for (const code of codes) {
        expect(source, `Falta la guarda defensiva ${code} en ${moduleName}`).toContain(`'${code}'`);
      }
    }

    // Detalle y Detalle de Cobranza responden preguntas contables distintas:
    // - Detalle = caja por fecha real de pago.
    // - Cobranza = cuota aplicada al año/período económico.
    // No deben volver a forzarse a tener el mismo total.
    const contableSource = backendModuleSources('contable');
    expect(contableSource).toContain("p.anio_aplicado = ?");
    expect(contableSource).toContain("p.id_periodo = ?");
    expect(contableSource).toContain("'criterio_cuotas_recaudadas' => 'PERIODO_APLICADO'");
  });

  test('los traits de Familias declaran sus dependencias cruzadas sin métodos indefinidos', async () => {
    const managementSource = read(path.join(
      backendRoot(),
      'modules',
      'socios',
      'familias_gestion.php',
    ));
    expect(managementSource).toContain(
      "abstract private static function familiasFiltroSociosOperativos(PDO $db, string $alias = 's'): string;",
    );
  });

  test('todo action usado por clientes API del frontend existe en el backend y está dentro del gate', async () => {
    const backendActions = new Set(registeredActions());
    const frontendActions = frontendApiActions();
    const missing = frontendActions.filter((action) => !backendActions.has(action));
    expect(missing, `Actions de frontend sin ruta backend funcional: ${missing.join(', ')}`).toEqual([]);
  });

  test('cada tarjeta literal del Dashboard tiene evidencia E2E, incluida cualquier caja nueva', async () => {
    const dashboardSource = read(path.join(frontendRoot(), 'src', 'components', 'Dashboard', 'Dashboard.jsx'));
    const dashboardSpec = read(path.join(__dirname, '04-dashboard.spec.js'));
    const labels = [
      ...[...dashboardSource.matchAll(/<MetricCard\b[^>]*\btitle="([^"]+)"/g)].map((match) => match[1]),
      ...[...dashboardSource.matchAll(/<DataItem\b[^>]*\blabel="([^"]+)"/g)].map((match) => match[1]),
    ];
    expect(labels.length, 'Dashboard sin tarjetas inventariables').toBeGreaterThan(0);
    for (const label of labels) {
      expect(dashboardSpec, `La tarjeta del Dashboard "${label}" no tiene evidencia E2E`).toContain(label);
    }
  });


  test('cada superficie de exportación del frontend está inventariada y Excel/PDF tienen ejecución E2E', async () => {
    const actualSurfaces = frontendExportModalOccurrences();
    expect(
      actualSurfaces,
      'Cambió la cantidad o ubicación de ModalExportarGlobal: agregá/actualizá su E2E antes de liberar.',
    ).toEqual(EXPORT_SURFACE_MANIFEST);

    const modalSource = read(path.join(frontendRoot(), 'src', 'components', 'Global', 'Modales', 'ModalExportarGlobal.jsx'));
    expect(modalSource).toContain('value: "excel"');
    expect(modalSource).toContain('value: "pdf"');
    expect(modalSource, 'Excel debe poder agrupar varias tablas contables dentro de una misma hoja').toContain('agruparSeccionesPorHoja');
    expect(modalSource, 'PDF debe conservar los tonos jerárquicos del diseño contable histórico').toContain('estiloFilaPdf');

    const ingresosSociosSource = read(path.join(frontendRoot(), 'src', 'components', 'Contable', 'IngresosSociosView.jsx'));
    expect(ingresosSociosSource).toContain('hoja: "Detalle de socios"');
    expect(ingresosSociosSource).toContain('hoja: "Detalle de cobranza"');
    expect(ingresosSociosSource).toContain('hoja: "Inscripciones"');
    expect(ingresosSociosSource).toContain('hoja: "Bajas"');
    expect(ingresosSociosSource).toContain('hoja: "Deudores"');
    expect(ingresosSociosSource, 'Detalle contable debe conservar el año real al que se aplicó el pago').toContain('{ label: "Año aplicado", key: "anio_aplicado" }');
    expect(ingresosSociosSource, 'Cobranza debe exportar resumen antes del desglose jerárquico').toContain('titulo: "Resumen de cobranza"');
    expect(ingresosSociosSource).toContain('titulo: "Detalle de cobranza (Esperado vs Recaudado)"');

    const sociosSpec = read(path.join(__dirname, '02-socios.spec.js'));
    const cuotasSpec = read(path.join(__dirname, '05-cuotas.spec.js'));
    const contableSpec = read(path.join(__dirname, '09-contable.spec.js'));
    for (const [name, source] of Object.entries({ sociosSpec, cuotasSpec, contableSpec })) {
      expect(source, `${name} debe ejecutar exportación Excel`).toContain("format: 'Excel'");
      expect(source, `${name} debe ejecutar exportación PDF`).toContain("format: 'PDF'");
    }
    expect(contableSpec).toContain('Exportar pestaña actual');
    expect(contableSpec).toContain('Exportar todas las pestañas');
    expect(contableSpec).toContain('Otros ingresos UI');
    expect(contableSpec).toContain('Egresos UI');

    const extendedUiSpec = read(path.join(__dirname, '10-cobertura-ui-total.spec.js'));
    expect(extendedUiSpec, 'Socios debe probar explícitamente el alcance de registros visibles').toContain('registros visibles');
    expect(extendedUiSpec, 'Contabilidad debe probar explícitamente Exportar detalle completo').toContain('detalle completo');
    expect(cuotasSpec, 'Cuotas debe conservar la exportación de todas las cuotas filtradas mediante el alcance por defecto').toContain("test('exporta la vista filtrada de cuotas en Excel y PDF'");
  });

  test('cada superficie modal de negocio está inventariada y conserva evidencia E2E', async () => {
    const actual = frontendModalOccurrences();
    expect(
      actual,
      'Cambió la cantidad o ubicación de modales de negocio: agregá/actualizá su E2E y el manifiesto antes de liberar.',
    ).toEqual(MODAL_SURFACE_MANIFEST);

    const rawDialogs = frontendRawDialogOccurrences();
    expect(
      rawDialogs,
      'Apareció o desapareció un role=dialog directo fuera de Global: inventarialo y agregá su apertura E2E antes de liberar.',
    ).toEqual(RAW_DIALOG_SURFACE_MANIFEST);

    const modalEvidenceByModule = {
      socios: ['02-socios.spec.js', ['Nuevo socio', 'Información del socio', 'Dar de baja al socio', 'Reactivar socio', 'Eliminar socio definitivamente', 'Nueva familia', 'Ficha de la familia', 'Eliminar definitivamente la familia']],
      categorias: ['03-categorias.spec.js', ['Nueva categoría', 'Historial de valores', 'Nuevo descuento familiar', 'Enviar descuento al historial']],
      cuotas: ['05-cuotas.spec.js', ['Registro por código de barras', 'Registro de pagos', 'Eliminar pago', 'Condonar cuota', 'Eliminar pago de inscripción']],
      configuracion: ['06-configuracion.spec.js', ['Agregar cobrador', 'Nuevo usuario', 'Eliminar usuario']],
      contable: ['09-contable.spec.js', ['Registrar ingreso', 'Editar ingreso', 'Registrar egreso', 'Editar egreso', 'Detalle mensual contable', 'Agregar persona o proveedor']],
      shell: ['01-navegacion.spec.js', ['Perfil de usuario']],
      logout: ['01-login.spec.js', ['Confirmar cierre de sesión']],
      facturacion: ['15-facturacion-arca.spec.js', ['Comprobantes fiscales', 'Revertir pago facturado', 'Resultado de la facturación', 'Confirmar pago']],
    };

    for (const [moduleName, [specName, tokens]] of Object.entries(modalEvidenceByModule)) {
      const source = read(path.join(__dirname, specName));
      for (const token of tokens) {
        expect(source, `Falta evidencia de apertura modal ${token} en ${moduleName}`).toContain(token);
      }
    }

    const extended = read(path.join(__dirname, '10-cobertura-ui-total.spec.js'));
    expect(extended).toContain('Motivo de baja');
    expect(extended).toContain('Eliminar Contado Anual');
    expect(extended).toContain('Secciones del balance anual');
  });

  test('los huecos UI críticos detectados por auditoría quedan fijados al release gate', async () => {
    for (const [area, evidence] of Object.entries(UI_COVERAGE_EVIDENCE)) {
      const file = path.join(__dirname, evidence.spec);
      expect(fs.existsSync(file), `Falta spec extendido para ${area}: ${evidence.spec}`).toBe(true);
      const source = read(file);
      for (const token of evidence.tokens) {
        expect(source, `Falta evidencia extendida ${token} en ${area}`).toContain(token);
      }
    }
  });

  test('los filtros funcionales críticos tienen evidencia E2E explícita y no sólo presencia visual', async () => {
    for (const [moduleName, evidence] of Object.entries(FUNCTIONAL_FILTER_EVIDENCE)) {
      const file = path.join(__dirname, evidence.spec);
      expect(fs.existsSync(file), `Falta spec de filtros para ${moduleName}: ${evidence.spec}`).toBe(true);
      const source = read(file);
      for (const token of evidence.tokens) {
        expect(source, `Falta evidencia del filtro/acción ${token} en ${moduleName}`).toContain(token);
      }
    }
  });

  test('cada superficie con scroll inteligente queda inventariada y tiene regresión funcional del mecanismo compartido y de Contabilidad', async () => {
    expect(
      frontendSmartScrollSurfaces(),
      'Cambió una integración de useSmartScrollRefresh: inventariá la superficie y agregá/actualizá su regresión antes de liberar.',
    ).toEqual(Object.keys(SMART_SCROLL_SURFACE_MANIFEST).sort());

    for (const [relative, attachmentToken] of Object.entries(SMART_SCROLL_SURFACE_MANIFEST)) {
      const source = read(path.join(frontendRoot(), relative));
      expect(source, `${relative} debe capturar la posición antes del refresh`).toContain('captureScroll');
      expect(source, `${relative} debe conectar el ref del scroll a una superficie real`).toContain(attachmentToken);
    }

    const hookSource = read(path.join(frontendRoot(), 'src', 'components', 'Global', 'useSmartScrollRefresh.js'));
    for (const token of ['tableTop', 'tableLeft', 'windowX', 'windowY', 'requestAnimationFrame', 'maxScrollTop', 'maxScrollLeft']) {
      expect(hookSource, `El hook compartido perdió ${token}`).toContain(token);
    }

    const contableSource = read(path.join(frontendRoot(), 'src', 'components', 'Contable', 'Contable.jsx'));
    for (const token of [
      'refreshKeepingTableScroll',
      'pendingTableScrollRef',
      'pendingWindowScrollRef',
      'tableBodyRef.current?.scrollTop',
      'window.scrollTo',
    ]) {
      expect(contableSource, `Contabilidad perdió su restauración de scroll: ${token}`).toContain(token);
    }

    const regressionSpec = read(path.join(__dirname, '13-regresiones-20260825.spec.js'));
    expect(regressionSpec).toContain('useSmartScrollRefresh conserva scroll vertical, horizontal y de ventana');
    expect(regressionSpec).toContain('Contabilidad conserva posición al eliminar y recargar Otros ingresos');
  });


  test('Playwright toma LOCAL/HOSTINGER exclusivamente del .env y no depende de la URL fija del config', async () => {
    const configSource = read(path.join(frontendRoot(), 'src', 'config', 'config.jsx'));
    // En modo E2E debe ganar siempre REACT_APP_API_URL. El valor fijo usado por
    // el sistema normal puede ser LOCAL u HOSTINGER y no debe condicionar el test.
    expect(configSource).toContain('const isE2E = process.env.REACT_APP_E2E === "1";');
    expect(configSource).toContain('process.env.REACT_APP_API_URL');
    expect(configSource).toContain('isE2E && configuredUrl');
    expect(
      configSource,
      'El testing no debe seleccionar entorno por window.location.hostname.',
    ).not.toContain('isRunningOnLocalhost');

    const envHelperSource = read(path.join(__dirname, 'helpers', 'env.helper.js'));
    expect(envHelperSource).toContain("process.env.REACT_APP_E2E = '1';");
    expect(envHelperSource).toContain('process.env.REACT_APP_API_URL = apiUrl;');

    // El navegador E2E debe identificarse aunque Playwright reutilice por error
    // un frontend ya levantado en modo normal y ese bundle no tenga E2E_HEADERS.
    const authFixtureSource = read(path.join(__dirname, 'fixtures', 'auth.fixture.js'));
    const loginSpecSource = read(path.join(__dirname, '01-login.spec.js'));
    expect(authFixtureSource).toContain("'x-rh-e2e': 'PLAYWRIGHT'");
    expect(loginSpecSource).toContain("'x-rh-e2e': 'PLAYWRIGHT'");

    const exportSource = read(path.join(
      frontendRoot(),
      'src',
      'components',
      'Global',
      'Modales',
      'ModalExportarGlobal.jsx',
    ));
    expect(
      exportSource,
      'Las exportaciones deben usar la misma URL central que el resto de la SPA.',
    ).toContain('import BASE_URL from "../../../config/config";');
    expect(exportSource).toContain('const apiBaseUrl = String(BASE_URL || "").trim();');
  });

  test('cleanup E2E queda aislado como infraestructura y no se confunde con funcionalidad del sistema', async () => {
    const technical = technicalActions();
    expect(technical).toEqual(['e2e_cleanup', 'e2e_guard_probe', 'e2e_integridad', 'e2e_residuos']);
    const functional = new Set(registeredActions());
    for (const action of technical) expect(functional.has(action)).toBe(false);
  });
});
