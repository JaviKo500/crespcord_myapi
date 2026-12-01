<?php

/**
 * PHPStan stub for vendored TCPDF (SPEC 139).
 *
 * lib/tcpdf/ ships inside the module but is excluded from analysis; this
 * names the class and the methods myapi calls so level 1 resolves them,
 * without scanning the library itself. Like tests/stubs/drupal7.stub.php,
 * it asserts names and never models behaviour.
 */

class TCPDF {

  /** Whether TCPDF prints its own "Powered by TCPDF" (protected in 6.x). */
  protected $tcpdflink = TRUE;

  public function __construct(...$arguments) {}

  public function setPrintHeader(...$arguments) {}

  public function setPrintFooter(...$arguments) {}

  public function setAutoPageBreak(...$arguments) {}

  public function SetMargins(...$arguments) {}

  public function SetTitle(...$arguments) {}

  public function SetCreator(...$arguments) {}

  public function SetFont(...$arguments) {}

  public function AddPage(...$arguments) {}

  public function write2DBarcode(...$arguments) {}

  public function write1DBarcode(...$arguments) {}

  public function Cell(...$arguments) {}

  public function SetXY(...$arguments) {}

  public function SetX(...$arguments) {}

  public function Image(...$arguments) {}

  public function GetY(...$arguments) {}

  public function writeHTMLCell(...$arguments) {}

  public function MultiCell(...$arguments) {}

  public function RoundedRect(...$arguments) {}

  public function setCellPaddings(...$arguments) {}

  public function GetStringWidth(...$arguments) {}

  public function getNumLines(...$arguments) {}

  public function Rect(...$arguments) {}

  public function Line(...$arguments) {}

  public function SetTextColorArray(...$arguments) {}

  public function setFontSpacing(...$arguments) {}

  public function Output(...$arguments) {}

}
