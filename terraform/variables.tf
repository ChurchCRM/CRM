variable "aws_region" {
  type    = string
  default = "us-east-2"
}

variable "project_name" {
  type    = string
  default = "churchcrm"
}

variable "ami_id" {
  type    = string
  default = ""
}

variable "availability_zone" {
  type    = string
  default = "us-east-2a"
}

variable "instance_type" {
  type    = string
  default = "t3.small"
}

variable "allowed_ssh_cidr" {
  type        = string
  description = "Administrator CIDR allowed to reach TCP/22."

  validation {
    condition     = var.allowed_ssh_cidr != "0.0.0.0/0" && var.allowed_ssh_cidr != "::/0"
    error_message = "allowed_ssh_cidr must be a restricted administrator CIDR."
  }
}

variable "root_volume_size_gb" {
  type    = number
  default = 20
}

variable "data_volume_size_gb" {
  type    = number
  default = 20
}
