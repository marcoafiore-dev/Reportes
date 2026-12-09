-- ==============================================================
-- Plataforma de Reportes — estructura inicial (fase 1)
-- Importar en phpMyAdmin con la base `db.reportes` seleccionada.
-- No crea usuarios: el primer administrador se crea desde setup.php.
-- La plataforma se conecta con db_connection.php ($conn mysqli).
-- ==============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS usuarios (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    usuario           VARCHAR(50)  NOT NULL,
    nombre            VARCHAR(120) NOT NULL,
    email             VARCHAR(150) NULL,
    password_hash     VARCHAR(255) NOT NULL,
    rol               ENUM('admin','usuario') NOT NULL DEFAULT 'usuario',
    activo            TINYINT(1)   NOT NULL DEFAULT 1,
    intentos_fallidos TINYINT UNSIGNED NOT NULL DEFAULT 0,
    bloqueado_hasta   DATETIME     NULL,
    ultimo_login      DATETIME     NULL,
    creado_en         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en    DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_usuarios_usuario (usuario)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Catálogo de reportes. Se sincroniza solo desde funciones.php
-- (catalogoReportes() en funciones.php; no hace falta cargarlo a mano); "activo" permite apagar uno sin
-- borrar el archivo.
CREATE TABLE IF NOT EXISTS reportes (
    codigo          VARCHAR(60)  NOT NULL,
    nombre          VARCHAR(150) NOT NULL,
    ruta            VARCHAR(255) NOT NULL,
    estado          ENUM('disponible','en_desarrollo') NOT NULL DEFAULT 'disponible',
    activo          TINYINT(1)   NOT NULL DEFAULT 1,
    sincronizado_en DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Permisos por reporte para usuarios NO admin (los admin ven todo).
CREATE TABLE IF NOT EXISTS permisos_reporte (
    usuario_id     INT UNSIGNED NOT NULL,
    reporte_codigo VARCHAR(60)  NOT NULL,
    creado_en      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (usuario_id, reporte_codigo),
    KEY idx_permisos_reporte (reporte_codigo),
    CONSTRAINT fk_permisos_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE,
    CONSTRAINT fk_permisos_reporte FOREIGN KEY (reporte_codigo) REFERENCES reportes (codigo) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Resultados de reportes ya calculados (por reporte + parámetros).
CREATE TABLE IF NOT EXISTS cache_reportes (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reporte     VARCHAR(60)  NOT NULL,
    params_hash CHAR(40)     NOT NULL,
    params_json TEXT         NOT NULL,
    datos       LONGTEXT     NOT NULL,
    creado_en   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    vence_en    DATETIME     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cache (reporte, params_hash),
    KEY idx_cache_vence (vence_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Consultas guardadas que esta plataforma creó en SAP (/SQLQueries),
-- con el hash del SQL: si el código cambia, se actualizan solas.
CREATE TABLE IF NOT EXISTS sap_consultas (
    codigo         VARCHAR(20)  NOT NULL,
    nombre         VARCHAR(100) NOT NULL,
    sql_hash       CHAR(40)     NOT NULL,
    companydb      VARCHAR(50)  NOT NULL,
    actualizado_en DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (codigo, companydb)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Auditoría: quién corrió qué, con qué parámetros y cuánto tardó.
CREATE TABLE IF NOT EXISTS log_ejecuciones (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    usuario_id  INT UNSIGNED NULL,
    reporte     VARCHAR(60)  NOT NULL,
    params_json TEXT         NULL,
    desde_cache TINYINT(1)   NOT NULL DEFAULT 0,
    duracion_ms INT UNSIGNED NOT NULL DEFAULT 0,
    filas       INT UNSIGNED NOT NULL DEFAULT 0,
    ok          TINYINT(1)   NOT NULL DEFAULT 1,
    error       TEXT         NULL,
    ip          VARCHAR(45)  NULL,
    creado_en   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_log_reporte (reporte, creado_en),
    KEY idx_log_usuario (usuario_id, creado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
