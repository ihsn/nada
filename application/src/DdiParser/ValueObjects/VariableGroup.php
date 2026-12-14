<?php

namespace Nada\DdiParser\ValueObjects;

class VariableGroup
{
    private $vgid;
    private $groupType;
    private $variableGroups;
    private $variables;
    private $label;
    private $definition;
    private $txt;
    private $universe;
    private $notes;
    private $concepts;

    public function __construct($vgid, $groupType, $variableGroups, $variables, $label, $definition, $txt = null, $universe = null, $notes = null, $concepts = null)
    {
        $this->vgid           = $vgid;
        $this->groupType      = $groupType;
        $this->variableGroups = $variableGroups;
        $this->variables      = $variables;
        $this->label          = $label;
        $this->definition     = $definition;
        $this->txt            = $txt;
        $this->universe       = $universe;
        $this->notes          = $notes;
        $this->concepts       = $concepts;
    }

    public static function fromArray(array $data)
    {
        return new self(
            isset($data['vgid'])            ? $data['vgid']            : null,
            isset($data['group_type'])      ? $data['group_type']      : null,
            isset($data['variable_groups']) ? $data['variable_groups'] : null,
            isset($data['variables'])       ? $data['variables']       : null,
            isset($data['label'])           ? $data['label']           : null,
            isset($data['definition'])      ? $data['definition']      : null,
            isset($data['txt'])             ? $data['txt']             : null,
            isset($data['universe'])        ? $data['universe']        : null,
            isset($data['notes'])           ? $data['notes']           : null,
            isset($data['concepts'])        ? $data['concepts']        : null
        );
    }

    public function getVgid()           { return $this->vgid; }
    public function getGroupType()      { return $this->groupType; }
    public function getVariableGroups() { return $this->variableGroups; }
    public function getVariables()      { return $this->variables; }
    public function getLabel()          { return $this->label; }
    public function getDefinition()     { return $this->definition; }
    public function getTxt()            { return $this->txt; }
    public function getUniverse()       { return $this->universe; }
    public function getNotes()          { return $this->notes; }
    public function getConcepts()       { return $this->concepts; }

    public function toArray()
    {
        return [
            'vgid'            => $this->vgid,
            'group_type'      => $this->groupType,
            'variable_groups' => $this->variableGroups,
            'variables'       => $this->variables,
            'label'           => $this->label,
            'definition'      => $this->definition,
            'txt'             => $this->txt,
            'universe'        => $this->universe,
            'notes'           => $this->notes,
            'concepts'        => $this->concepts,
        ];
    }
}
